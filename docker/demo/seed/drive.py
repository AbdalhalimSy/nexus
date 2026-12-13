"""Drive the demo install through its real dashboard API and MCP endpoint, so every
record (accounts, agents, drafts, approvals, audit log) is produced by the app itself."""
import http.cookiejar
import json
import os
import sys
import urllib.parse
import urllib.request

BASE = os.environ.get("NEXUS_URL", "http://127.0.0.1:8000")
MAIL_HOST = os.environ.get("MAIL_HOST", "127.0.0.1")
OWNER = (os.environ.get("NEXUS_DEMO_OWNER_EMAIL", "maya@fernhill.studio"), os.environ.get("NEXUS_DEMO_OWNER_PASSWORD", "Fernhill-demo-2026"))
jar = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
state = {}


def xsrf():
    for c in jar:
        if c.name == "XSRF-TOKEN":
            return urllib.parse.unquote(c.value)
    return ""


def api(method, path, body=None, ok=(200, 201)):
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(BASE + "/api/" + path, data=data, method=method)
    req.add_header("Accept", "application/json")
    req.add_header("Content-Type", "application/json")
    req.add_header("X-XSRF-TOKEN", xsrf())
    req.add_header("Referer", BASE + "/")
    try:
        with opener.open(req) as r:
            return json.loads(r.read() or b"{}")
    except urllib.error.HTTPError as e:
        print(method, path, e.code, e.read()[:600], file=sys.stderr)
        raise


class Mcp:
    def __init__(self, token, client):
        self.token, self.client, self.session, self.n = token, client, None, 0
        self.rpc("initialize", {"protocolVersion": "2025-06-18", "capabilities": {}, "clientInfo": {"name": client, "version": "1.0"}})
        self.rpc("notifications/initialized", None, notify=True)

    def rpc(self, method, params, notify=False):
        self.n += 1
        msg = {"jsonrpc": "2.0", "method": method}
        if params is not None:
            msg["params"] = params
        if not notify:
            msg["id"] = self.n
        req = urllib.request.Request(BASE + "/mcp", data=json.dumps(msg).encode(), method="POST")
        req.add_header("Authorization", "Bearer " + self.token)
        req.add_header("Content-Type", "application/json")
        req.add_header("Accept", "application/json, text/event-stream")
        req.add_header("User-Agent", self.client)
        if self.session:
            req.add_header("Mcp-Session-Id", self.session)
        with urllib.request.urlopen(req) as r:
            self.session = r.headers.get("Mcp-Session-Id") or self.session
            raw = r.read().decode()
        if notify or not raw.strip():
            return None
        if raw.lstrip().startswith("data:") or "\ndata:" in raw:
            raw = [l[5:] for l in raw.splitlines() if l.startswith("data:")][-1]
        return json.loads(raw)

    def tool(self, name, **args):
        res = self.rpc("tools/call", {"name": name, "arguments": args})["result"]
        if res.get("isError"):
            print("  (expected in the demo) denied:", name, "-", res["content"][0]["text"][:120])
        return res.get("structuredContent") or {}


# ------------------------------------------------------------------ owner setup
opener.open(BASE + "/api/auth/me")
api("POST", "auth/login", {"email": OWNER[0], "password": OWNER[1]})

common = dict(imap_host=MAIL_HOST, imap_port=3143, imap_encryption="none", smtp_host=MAIL_HOST, smtp_port=3025, smtp_encryption="none")
work = api("POST", "accounts", dict(name="Work", email_address="maya@fernhill.studio", from_name="Maya Rahman", username="maya@fernhill.studio", password="demo-pass", sent_folder="Sent", drafts_folder="Drafts", **common))["data"]
studio = api("POST", "accounts", dict(name="Studio inbox", email_address="hello@fernhill.studio", from_name="Fernhill Studio", username="hello@fernhill.studio", password="demo-pass", sent_folder="Sent", drafts_folder="Drafts", **common))["data"]
for acc in (work, studio):
    api("POST", f"accounts/{acc['id']}/test-imap", {})
    api("POST", f"accounts/{acc['id']}/test-smtp", {})

ALL = ["can_read", "can_search", "can_read_attachments", "can_draft", "can_request_send", "can_execute_approved_send", "can_mark", "can_move"]


def grant(account, abilities, folders=None):
    g = {"account_id": account["id"], "allowed_folders": folders}
    g.update({a: a in abilities for a in ALL})
    return g


claude = api("POST", "agents", {"name": "Claude Desktop", "description": "Daily inbox assistant: triage, summaries and reply drafts.", "client_type": "claude"})
api("PUT", f"agents/{claude['data']['id']}/permissions", {"grants": [
    grant(work, ["can_read", "can_search", "can_read_attachments", "can_draft", "can_request_send", "can_execute_approved_send", "can_mark"]),
    grant(studio, ["can_read", "can_search"]),
]})

codex = api("POST", "agents", {"name": "Lead triage (Codex)", "description": "Sorts new-business email in the studio inbox and drafts first replies.", "client_type": "codex"})
api("PUT", f"agents/{codex['data']['id']}/permissions", {"grants": [
    grant(studio, ["can_read", "can_search", "can_draft", "can_request_send", "can_mark", "can_move"], ["INBOX", "Leads"]),
]})

cursor = api("POST", "agents", {"name": "Invoice watcher", "description": "Reads payment notifications. Read-only.", "client_type": "cursor"})
api("PUT", f"agents/{cursor['data']['id']}/permissions", {"grants": [grant(work, ["can_read", "can_search"], ["INBOX"])]})

# ------------------------------------------------------------------ agents at work
c = Mcp(claude["token"], "claude-desktop/1.9")
c.tool("list_email_accounts")
inbox = c.tool("list_emails", account_id=work["id"], folder="INBOX", per_page=20)
msgs = inbox.get("messages", [])
by_subject = {m["subject"]: m for m in msgs}
c.tool("search_emails", account_id=work["id"], query="invoice")
daniel = next(m for m in msgs if m["subject"].startswith("Re: Patient portal"))
c.tool("get_email_thread", account_id=work["id"], folder="INBOX", uid=daniel["uid"])
c.tool("read_email", account_id=work["id"], folder="INBOX", uid=daniel["uid"])
contract = next(m for m in msgs if m["subject"].startswith("Q1 retainer"))
c.tool("list_email_attachments", account_id=work["id"], folder="INBOX", uid=contract["uid"])
c.tool("request_email_send", account_id=work["id"], mode="reply", source_folder="INBOX", source_uid=daniel["uid"],
       body_text="Hi Daniel,\n\nYes, we can run the patient usability round in week two (January 19–23). I'll shift the prototype review to January 16 so we have the clinic sessions booked in time.\n\nUpdated timeline PDF coming Wednesday as promised.\n\nBest,\nMaya",
       idempotency_key="claude-daniel-timeline-reply-01")
sara = next(m for m in msgs if m["subject"].startswith("Coffee"))
c.tool("create_email_draft", account_id=work["id"], mode="reply", source_folder="INBOX", source_uid=sara["uid"],
       body_text="Hi Sara!\n\nYes, coffee would be lovely. Does Wednesday at 10:00 work? There's a good place next to the studio.\n\nAnd I'd love to hear about the freelancer. We're hiring in January.\n\nMaya")
priya = next(m for m in msgs if m["subject"].startswith("Invoice FS"))
c.tool("request_email_send", account_id=work["id"], mode="reply", source_folder="INBOX", source_uid=priya["uid"],
       body_text="Thanks Priya! Yes please, send the reminder to Maison Moreau on Monday. Keep it friendly, they're a new client.\n\nMaya",
       idempotency_key="claude-priya-reminder-01")

x = Mcp(codex["token"], "codex-cli/0.84")
leads = x.tool("list_emails", account_id=studio["id"], folder="INBOX", per_page=20).get("messages", [])
elena = next(m for m in leads if "Maison Moreau" in m["subject"])
x.tool("read_email", account_id=studio["id"], folder="INBOX", uid=elena["uid"])
x.tool("request_email_send", account_id=studio["id"], mode="reply", source_folder="INBOX", source_uid=elena["uid"],
       body_text="Bonjour Elena,\n\nThank you for reaching out. Maison Moreau sounds like a lovely project, and pre-orders for cakes and catering are exactly the kind of flow we enjoy designing.\n\nWe'd be happy to talk next week. Would Tuesday at 14:00 or Thursday at 10:00 (CET) work for you? I'll bring a few examples of ordering flows we've built for food and retail clients.\n\nA launch before Easter is realistic if we start discovery in January.\n\nBest regards,\nMaya Rahman\nFounder, Fernhill Studio",
       idempotency_key="codex-moreau-intro-01")
noah = next(m for m in leads if m["subject"].startswith("Quick question"))
x.tool("request_email_send", account_id=studio["id"], mode="reply", source_folder="INBOX", source_uid=noah["uid"],
       body_text="Hi Noah,\n\nThanks for asking! We do take on smaller sites. A 5-page website for a practice usually starts at €4,500, including design, build and a CMS your team can update.\n\nHappy to jump on a 20-minute call if that helps.\n\nBest,\nFernhill Studio",
       idempotency_key="codex-noah-pricing-01")
# Out of scope: the triage agent tries the Work mailbox and a folder it was not given.
x.tool("list_emails", account_id=work["id"], folder="INBOX")
x.tool("list_emails", account_id=studio["id"], folder="Sent")

i = Mcp(cursor["token"], "cursor/2.3")
i.tool("search_emails", account_id=work["id"], query="invoice paid")
i.tool("create_email_draft", account_id=work["id"], to=["priya@ledgerline.co"], body_text="Thanks")  # denied: read-only

approvals = api("GET", "approvals")["data"]
print(f"Agents made {len(approvals)} send requests.")

# Owner approves and sends the reply to Priya, so history includes a delivered message.
pr = next(a for a in approvals if "priya@" in (a.get("summary") or ""))
detail = api("GET", f"approvals/{pr['request_id']}")["data"]
api("POST", f"approvals/{pr['request_id']}/approve", {"payload_hash": detail["payload_hash"], "send_now": True, "note": "Looks good."})
print("Approved and sent one reply:", api("GET", f"approvals/{pr['request_id']}")["data"]["status"])
