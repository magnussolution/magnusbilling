#!/bin/bash
# Allow atomic replacements without making /etc/asterisk writable by Apache.
set -eu
cd /etc/asterisk
install -d -o root -g asterisk -m 2770 sip-peers
exec 9<sip-peers
flock -x 9
for name in pjsip_magnus_user.conf voicemail_magnus.conf; do
    target="sip-peers/$name"
    if [ -L "$name" ]; then
        [ "$(readlink "$name")" = "$target" ] && [ -f "$target" ] && [ ! -L "$target" ] || exit 1
        continue
    fi
    # Keep the live inode available throughout the switch, including on retry.
    [ -f "$name" ] || install -o asterisk -g asterisk -m 0660 /dev/null "$name"
    chown asterisk:asterisk "$name"
    chmod 0640 "$name"
    if [ ! -e "$target" ]; then
        ln "$name" "$target"
    fi
    [ ! -L "$target" ] && [ "$target" -ef "$name" ] || exit 1
    ln -s "$target" ".$name.$$"
    mv -Tf ".$name.$$" "$name"
done

# Direct DID calls supply the remote SIP URI. This endpoint has no inbound match.
if [ -f pjsip.conf ] && ! grep -Eiq '^[[:space:]]*\[magnus-did\]' pjsip.conf; then
    cat >> pjsip.conf <<'PJSIP'

[magnus-did]
type=endpoint
identify_by=ip
context=magnus-did-outbound-only
disallow=all
allow=ulaw,alaw,g729,gsm,opus
direct_media=no
dtmf_mode=rfc4733
PJSIP
    if asterisk -rx 'core show uptime' >/dev/null 2>&1; then
        asterisk -rx 'pjsip reload'
    fi
fi
