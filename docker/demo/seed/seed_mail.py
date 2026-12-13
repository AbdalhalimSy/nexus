"""Seed the local GreenMail server with a realistic, entirely fictional mailbox."""
import imaplib
import os
import time
from datetime import datetime, timedelta, timezone
from email.message import EmailMessage
from email.utils import format_datetime, make_msgid

NOW = datetime.now(timezone(timedelta(hours=1))).replace(microsecond=0)
HOST = os.environ.get("MAIL_HOST", "127.0.0.1")
PORT = int(os.environ.get("MAIL_IMAP_PORT", "3143"))


def connect(user):
    for _ in range(60):
        try:
            imap = imaplib.IMAP4(HOST, PORT)
            imap.login(user, "demo-pass")
            return imap
        except (OSError, imaplib.IMAP4.error):
            time.sleep(2)
    raise SystemExit("Mail server did not come up.")


def reset(imap, folders):
    """Empty the mailbox, so starting the demo again does not duplicate messages."""
    for folder in folders:
        imap.delete(folder)
    imap.select("INBOX")
    imap.store("1:*", "+FLAGS", "\\Deleted")
    imap.expunge()


def pdf_bytes(title: str) -> bytes:
    body = f"BT /F1 18 Tf 72 720 Td ({title}) Tj ET".encode()
    objs = [
        b"<< /Type /Catalog /Pages 2 0 R >>",
        b"<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>",
        b"<< /Length %d >>\nstream\n" % len(body) + body + b"\nendstream",
        b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
    ]
    out = b"%PDF-1.4\n"
    offsets = []
    for i, o in enumerate(objs, 1):
        offsets.append(len(out))
        out += b"%d 0 obj\n" % i + o + b"\nendobj\n"
    xref = len(out)
    out += b"xref\n0 %d\n0000000000 65535 f \n" % (len(objs) + 1)
    for off in offsets:
        out += b"%010d 00000 n \n" % off
    out += b"trailer << /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n" % (len(objs) + 1, xref)
    return out + b"\n" + b"%" + b" " * 40000  # realistic size


def msg(frm, to, subject, body, ago_hours, html=None, cc=None, reply_to_msg=None, attachments=(), mid=None):
    m = EmailMessage()
    m["From"] = frm
    m["To"] = to
    if cc:
        m["Cc"] = cc
    m["Subject"] = subject
    m["Date"] = format_datetime(NOW - timedelta(hours=ago_hours))
    m["Message-ID"] = mid or make_msgid(domain=frm.split("@")[-1].rstrip(">"))
    if reply_to_msg is not None:
        m["In-Reply-To"] = reply_to_msg["Message-ID"]
        refs = (reply_to_msg.get("References", "") + " " + reply_to_msg["Message-ID"]).strip()
        m["References"] = refs
    m.set_content(body)
    if html:
        m.add_alternative(html, subtype="html")
    for name, ctype, data in attachments:
        maintype, subtype = ctype.split("/")
        m.add_attachment(data, maintype=maintype, subtype=subtype, filename=name)
    return m


def append(imap, folder, m, seen=True, flagged=False):
    flags = " ".join(f for f, on in (("\\Seen", seen), ("\\Flagged", flagged)) if on)
    date = imaplib.Time2Internaldate(time.mktime(datetime.strptime(m["Date"], "%a, %d %b %Y %H:%M:%S %z").timetuple()))
    typ, data = imap.append(folder, f"({flags})" if flags else None, date, m.as_bytes())
    assert typ == "OK", (folder, data)


MAYA = "Maya Rahman <maya@fernhill.studio>"
HELLO = "Fernhill Studio <hello@fernhill.studio>"

# ---------------------------------------------------------------- maya@ (Work)
w = connect("maya@fernhill.studio")
reset(w, ("Sent", "Drafts", "Archive", "Clients"))
for f in ("Sent", "Drafts", "Archive", "Clients"):
    w.create(f)

daniel1 = msg("Daniel Okafor <daniel.okafor@brightwaterhealth.co>", MAYA,
              "Patient portal redesign — revised timeline",
              """Hi Maya,

Thanks again for the workshop last week. The team is still talking about the appointment-booking flow you sketched.

Our compliance review slipped, so we can't start the build sprint on January 5 as planned. Could we move kickoff to Monday, January 12? Everything else in the SOW stays the same.

Two smaller things:
1. Can you send the updated timeline as a PDF before our board call on Thursday?
2. Priya from our IT team will join the kickoff. She'll want to see the accessibility checklist.

Best,
Daniel Okafor
Head of Digital, Brightwater Health""", 52)
append(w, "INBOX", daniel1)
maya_reply = msg(MAYA, "Daniel Okafor <daniel.okafor@brightwaterhealth.co>", "Re: Patient portal redesign — revised timeline",
                 """Hi Daniel,

January 12 works for us. I'll move the design sprint back a week and send the revised timeline by Wednesday.

Happy to walk Priya through the accessibility checklist at kickoff.

Maya""", 49, reply_to_msg=daniel1)
append(w, "Sent", maya_reply)
daniel2 = msg("Daniel Okafor <daniel.okafor@brightwaterhealth.co>", MAYA, "Re: Patient portal redesign — revised timeline",
              """Perfect, thank you. One more question: could the usability round with patients happen in the second week instead of the third? Our clinic partners are closed the week of January 26.

If that's tight, tell me and we'll find a way.

Daniel""", 5, reply_to_msg=maya_reply)
append(w, "INBOX", daniel2, seen=False, flagged=True)

append(w, "INBOX", msg("Tom Becker <tom@alderfinch.legal>", MAYA, "Q1 retainer agreement — signature needed",
                        """Hi Maya,

Attached is the Q1 retainer agreement with Brightwater Health, with the changes we discussed:

- Payment terms now net 30 (was net 45)
- IP assignment on final payment, not on delivery
- Liability cap at fees paid in the prior 3 months

If you're happy with it, please sign by Friday so Daniel's team can countersign before the holidays.

Tom Becker
Alder & Finch Legal""", 26, attachments=[("Fernhill_Brightwater_Q1_Retainer_v3.pdf", "application/pdf", pdf_bytes("Q1 Retainer Agreement v3"))]), seen=False)

append(w, "INBOX", msg("Jonas Weber <jonas@fernhill.studio>", MAYA, "Usability test recordings + notes",
                        """Hey Maya,

All 8 sessions from Tuesday are uploaded. Quick summary:

- 6 of 8 people found "Book appointment" in under 10 seconds
- The insurance step is the main drop-off: 3 people gave up there
- Nobody understood "Care team" in the nav. Everyone expected "My doctors"

Spreadsheet with timings attached. I'd like 30 minutes tomorrow to agree on fixes before we update the prototype.

Jonas""", 20, attachments=[("usability-round-2-timings.csv", "text/csv", b"participant,task,seconds,completed\nP1,book,8,yes\nP2,book,6,yes\nP3,insurance,95,no\nP4,book,9,yes\nP5,insurance,120,no\nP6,book,7,yes\nP7,insurance,88,no\nP8,book,12,yes\n")]))

append(w, "INBOX", msg("Priya Nair <priya@ledgerline.co>", MAYA, "Invoice FS-2026-118 paid",
                        """Hi Maya,

Brightwater Health paid invoice FS-2026-118 (€14,200.00) this morning. I've reconciled it in the books.

Two invoices are still open:
- FS-2026-121, Maison Moreau discovery: €3,500, due Dec 20
- FS-2026-124, Kestrel Bikes retainer: €2,800, due Jan 3

Want me to send a friendly reminder on the Moreau one next week?

Priya
Ledgerline Accounting""", 30))

append(w, "INBOX", msg("Sara Lindqvist <sara@lindqvist.design>", MAYA, "Coffee next week?",
                        """Hi Maya!

I'm in town from Tuesday to Thursday next week for the design systems meetup. Coffee? I'd love to hear how the studio is doing. I also have a freelancer who might be a good fit for your team.

Sara""", 9), seen=False)

append(w, "INBOX", msg("Design Systems Weekly <issue@designsystemsweekly.news>", MAYA, "Issue #212: Tokens at scale, and when not to use them",
                        "This week: how three teams migrated to design tokens, a field guide to component APIs, and 6 new open-source icon sets.",
                        14, html="<h2>Issue #212</h2><p>This week: how three teams migrated to <b>design tokens</b>, a field guide to component APIs, and 6 new open-source icon sets.</p><img src=\"https://designsystemsweekly.news/pixel.gif\" width=\"1\" height=\"1\">"))

append(w, "INBOX", msg("Kestrel Bikes <ops@kestrelbikes.co>", MAYA, "Re: App store screenshots for the v3 launch",
                        """Hi Maya, the new screenshots look great. Marketing approved all six. Can we get the German versions by the 18th?

Thanks,
Lena""", 34))

append(w, "INBOX", msg("Skyward Travel <bookings@skywardtravel.co>", MAYA, "Itinerary: Lisbon, Jan 21–24",
                        "Your booking SKY-48XQ2 is confirmed. Departure Jan 21, 08:40. Hotel: Casa do Largo, 3 nights.", 70))

append(w, "Archive", msg("Daniel Okafor <daniel.okafor@brightwaterhealth.co>", MAYA, "Signed SOW — patient portal", "Attached is the countersigned SOW. Looking forward to it!", 400))

append(w, "Clients", msg("Elena Moreau <elena@maisonmoreau.fr>", MAYA, "Discovery workshop notes", "Thanks for Thursday! Notes attached in the shared folder.", 180))
w.logout()

# ---------------------------------------------------------------- hello@ (Studio inbox)
h = connect("hello@fernhill.studio")
reset(h, ("Sent", "Drafts", "Leads"))
for f in ("Sent", "Drafts", "Leads"):
    h.create(f)

append(h, "INBOX", msg("Elena Moreau <elena@maisonmoreau.fr>", HELLO, "New website for Maison Moreau (12 bakeries)",
                        """Hello Fernhill team,

I run marketing for Maison Moreau, a family bakery group with 12 shops in Lyon and Annecy. Our website is 9 years old and doesn't support online pre-orders, which is now about 30% of our phone calls.

We're looking for a studio to:
- redesign the site (FR/EN)
- design an online pre-order flow for cakes and catering
- help us choose a platform our team can update themselves

Budget is around €18–22k, and we'd like to launch before Easter. Could we have a call next week?

Merci,
Elena Moreau
Marketing Director, Maison Moreau""", 18), seen=False, flagged=True)

append(h, "INBOX", msg("Ahmed Saleh <ahmed.saleh.design@mailbox.org>", HELLO, "Application: Junior Product Designer",
                        """Hi,

I'm applying for the Junior Product Designer role. I graduated in July and spent the last 5 months interning at a health-tech startup, where I redesigned their onboarding (completion went from 41% to 63%).

Portfolio and CV attached.

Best regards,
Ahmed Saleh""", 28, attachments=[("Ahmed_Saleh_CV_2026.pdf", "application/pdf", pdf_bytes("Ahmed Saleh - CV"))]), seen=False)

append(h, "INBOX", msg("Product Craft Summit <speakers@productcraftsummit.org>", HELLO, "Speaking invitation: Product Craft Summit 2027",
                        "We'd love Maya to give a 25-minute talk on designing for healthcare at Product Craft Summit, May 14–15, 2027 in Rotterdam. Travel and accommodation are covered.",
                        40))

append(h, "INBOX", msg("Noah Brandt <noah@brandt-co.de>", HELLO, "Quick question about your pricing",
                        "Hi, do you take on small projects (a 5-page site for a physiotherapy practice)? What's your typical starting price?", 7), seen=False)

append(h, "INBOX", msg("Hostwell Billing <billing@hostwell.io>", HELLO, "Your plan renews on Dec 28",
                        "Your Business plan (fernhill.studio) renews on Dec 28 for €19/month.", 60))

append(h, "Leads", msg("Kestrel Bikes <ops@kestrelbikes.co>", HELLO, "App redesign inquiry", "Hi! We'd like to talk about redesigning our rental app.", 900))
h.logout()
print("Seeded demo mailboxes.")
