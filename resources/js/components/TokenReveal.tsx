import { KeyRound } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ConnectionInstructions } from '@/components/ConnectionInstructions';
import { CopyField } from '@/components/common';

export function TokenReveal({ token, mcpUrl, agentName, onClose }: { token: string | null; mcpUrl: string; agentName?: string; onClose: () => void }) {
    return (
        <Dialog open={!!token} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-h-[92vh] overflow-y-auto sm:max-w-2xl" onInteractOutside={(e) => e.preventDefault()}>
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2 font-display text-3xl font-normal">
                        <KeyRound className="size-5 text-primary" /> Agent credential{agentName ? ` · ${agentName}` : ''}
                    </DialogTitle>
                    <DialogDescription>
                        Copy this token now. Only its SHA-256 hash is stored, so it <strong>cannot be shown again</strong>. The agent still has no mailbox access until you grant
                        permissions.
                    </DialogDescription>
                </DialogHeader>
                {token && (
                    <>
                        <CopyField value={token} secret />
                        <ConnectionInstructions mcpUrl={mcpUrl} token={token} />
                    </>
                )}
                <div className="flex justify-end">
                    <Button onClick={onClose}>I have stored the token</Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}
