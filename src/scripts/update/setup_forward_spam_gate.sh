#!/bin/bash
# Don't forward spam to other mail servers.
#
# Every inbound message is scanned once, in acl_check_data, and tagged
# `X-Spam-Flag: YES` or `NO`. Anything over the refuse limit (REQAD_SPAM_REFUSE,
# setup_spam_refuse.sh) is refused there and never arrives. Everything between
# the account's threshold and that limit is accepted, and the stock `forwards`
# router would send it on to wherever the address forwards -- Gmail, Outlook --
# from this server's IP. Those providers score the IP for the spam, and before
# long all mail from the server lands in junk or is refused.
#
# So for a message marked as spam the forwards router keeps only the targets
# that are mailboxes on THIS server (+local_domains): passing spam to them costs
# no reputation, and they file it in their spam folder like direct mail. Targets
# elsewhere, pipes and files are left out. Nothing is scanned a second time: the
# router reads the verdict the DATA ACL already wrote. The router stays
# `unseen`, so the address still goes on to the routers below it:
#
#   contact: dj@here, dt@here       both get it (in their spam folder)
#   contact: someone@gmail.com      list ends up empty, the router declines:
#                                   the mailbox gets it if the address has one,
#                                   else the dropper router discards it
#   contact: dj@here, x@gmail.com   only dj@here gets it
#
# None of these bounce, which matters: a bounce to the forged sender of a spam
# is backscatter. (The first version of this gate skipped the whole forward,
# so spam to a forward-only address that pointed at local mailboxes was lost.)
#
# Nothing is logged for a target left out; the spam verdict itself is already in
# main.log ("SpamAssassin as <account> detected message as spam (7.6)").
# `:blackhole:` looks like the obvious way to log it and must NOT be used: a
# redirect router that accepts the address stops it there despite `unseen`, and
# the mailbox copy is lost with the forward.
#
# The switch is the macro REQAD_NO_FORWARD_SPAM (yes|no), a plain column-zero
# `NAME = value` line the panel edits through the ordinary settings path
# (Email > Exim > Settings > Forwarding). Default yes. A value already set is
# kept across a re-run.
#
# The header cannot be forged past the gate: acl_check_data strips any
# X-Spam-* header an unauthenticated sender supplies before it scans.
#
# Idempotent, splices on content rather than line numbers, and validates the
# result with `exim -bV -C` on a root-owned scratch copy before installing it.
#
# Usage:  bash /usr/local/reqad/scripts/update/setup_forward_spam_gate.sh [exim.conf]
#         (no argument = /etc/exim/exim.conf, and exim is reloaded on success)

set -u
export LC_ALL=C

LIVE=/etc/exim/exim.conf
TARGET=${1:-$LIVE}
STAMP=$(date +%Y%m%d-%H%M%S)
MACRO=REQAD_NO_FORWARD_SPAM

[ "$(id -u)" -eq 0 ] || { echo "ERROR: must run as root" >&2; exit 1; }
[ -f "$TARGET" ] || { echo "ERROR: $TARGET not found" >&2; exit 1; }

# An exim.conf without the stock forwards router is not one of ours.
grep -qE '^forwards:[[:space:]]*$' "$TARGET" || {
    echo "No forwards router in $TARGET — nothing to do."; exit 0; }

CAND=$(mktemp) || exit 1
trap 'rm -f "$CAND" "$CAND.new" "$CAND.gate" "$CAND.whole"' EXIT

# Carry an admin's choice across; anything else becomes the default.
CUR=$(sed -n "s/^$MACRO[ \t]*=[ \t]*//p" "$TARGET" | head -1 | tr -d ' \t')
case "$CUR" in yes|no) ;; *) CUR=yes ;; esac

# ── 1. the macro, in its own marker block, before the first `begin` ─────────
# Rebuilt every run (with the blank line after it, so the result is
# byte-identical on a re-run). A bare line the panel may have written into
# its own managed block is removed too, or there would be two definitions and
# exim refuses a macro defined twice.
perl -0777 -pe '
  my $n = 0;
  s/^\#\#\# --- Reqad managed \(forward-spam\) --- \#\#\#\n.*?^\#\#\# --- end Reqad managed \(forward-spam\) --- \#\#\#\n\n?/$n++ ? "" : "\@\@REQAD_MACRO_BLOCK\@\@\n"/gmse;
  s/^REQAD_NO_FORWARD_SPAM[ \t]*=.*\n//gm;
' "$TARGET" > "$CAND" || { echo "ERROR: strip failed" >&2; exit 1; }

BEGIN_AT=$(grep -nE '^begin[[:space:]]+[a-z]+' "$CAND" | head -1 | cut -d: -f1)
[ -n "$BEGIN_AT" ] || { echo "ERROR: no 'begin' section in $TARGET" >&2; exit 1; }

BLOCK="### --- Reqad managed (forward-spam) --- ###
# yes = mail tagged X-Spam-Flag: YES is forwarded only to mailboxes here.
# Edited from the panel: Email > Exim > Settings > Forwarding.
$MACRO = $CUR
### --- end Reqad managed (forward-spam) --- ###
"
# The block goes back where it was (another script keeps its own block before
# the same `begin`, so "just before begin" would swap them on every run);
# a new one goes just before the first `begin`.
if grep -q '^@@REQAD_MACRO_BLOCK@@$' "$CAND"; then
    awk -v block="$BLOCK" '/^@@REQAD_MACRO_BLOCK@@$/ { printf "%s\n", block; next } { print }' \
        "$CAND" > "$CAND.new" && mv "$CAND.new" "$CAND"
else
    awk -v at="$BEGIN_AT" -v block="$BLOCK" 'NR == at { printf "%s\n", block } { print }' \
        "$CAND" > "$CAND.new" && mv "$CAND.new" "$CAND"
fi

# ── 2. the forwards router's data and condition ─────────────────────────────
# Rebuilt on every run so a re-run converges: every condition line in the
# router (continuations included) and our own comment lines are dropped, and
# the gated data line is written in place of the old one, followed by the one
# condition the router had before, the retired spamcheck router's
# `!eq{$received_protocol}{spam-scanned}` guard (dead since that router went,
# kept so this cannot change what it did). Only lines inside the forwards
# router are touched -- from `forwards:` to the next blank line.
#
# The data line is replaced only when it is the stock lookup or one of ours
# (it mentions the macro). Earlier forms, all converged here:
#   - stock data + the spam-scanned condition
#   - stock data + a condition that declined the whole forward for spam
#   - a data line that turned spam into :blackhole: (lost the mailbox copy)
# A data line someone wrote by hand is kept, with the whole-forward condition.
#
# ${filter} gets the list already looked up, so the match_domain inside it
# (which may set $domain_data) never changes the file name being read.
STOCK_DATA='  data = ${lookup{$local_part}lsearch{/etc/exim/forwards/${domain_data}}}'
cat > "$CAND.gate" <<'GATE_END'
  # Reqad: when the message is marked as spam and REQAD_NO_FORWARD_SPAM is yes,
  # forward it only to mailboxes on this server; none left = the router declines.
  data = ${if and{{eq{REQAD_NO_FORWARD_SPAM}{yes}}{eqi{$h_X-Spam-Flag:}{YES}}}{${filter{<, ${lookup{$local_part}lsearch{/etc/exim/forwards/${domain_data}}}}{match_domain{${domain:$item}}{+local_domains}}}}{${lookup{$local_part}lsearch{/etc/exim/forwards/${domain_data}}}}}
  condition = ${if eq{$received_protocol}{spam-scanned}{no}{yes}}
GATE_END
cat > "$CAND.whole" <<'GATE_END'
  # Reqad: skip the forward when the message is marked as spam and
  # REQAD_NO_FORWARD_SPAM is yes. Declining (not :blackhole:) keeps unseen working.
  condition = ${if or{{eq{$received_protocol}{spam-scanned}}{and{{eq{REQAD_NO_FORWARD_SPAM}{yes}}{eqi{$h_X-Spam-Flag:}{YES}}}}}{no}{yes}}
GATE_END
awk -v gf="$CAND.gate" -v wf="$CAND.whole" -v stock="$STOCK_DATA" '
  # consume a value and its continuation lines; all of its text is left in `seen`
  function swallow() { seen = $0; while ($0 ~ /\\[ \t]*$/ && (getline) > 0) seen = seen "\n" $0 }
  function emit(f,   l) { while ((getline l < f) > 0) print l; close(f) }
  function norm(x) { gsub(/[ \t]+/, " ", x); sub(/^ /, "", x); sub(/ $/, "", x); return x }
  /^forwards:[ \t]*$/ { inr = 1; print; next }
  inr && /^[ \t]*$/   { inr = 0 }
  inr && /^[ \t]*#/ && (/REQAD_NO_FORWARD_SPAM/ || /Reqad: skip the forward/ || /forward it only to mailboxes on this server/) { next }
  inr && /^[ \t]+condition[ \t]*=/ { swallow(); next }
  inr && /^[ \t]+data[ \t]*=/ {
      swallow()
      if (seen ~ /REQAD_NO_FORWARD_SPAM/ || norm(seen) == norm(stock)) emit(gf)
      else if (seen ~ /\n/) { print seen; print "  UNEXPECTED_MULTILINE_DATA" }
      else { print seen; emit(wf) }
      next
  }
  { print }
' "$CAND" > "$CAND.new" && mv "$CAND.new" "$CAND" || { echo "ERROR: router rewrite failed" >&2; exit 1; }
rm -f "$CAND.gate" "$CAND.whole"
grep -q UNEXPECTED_MULTILINE_DATA "$CAND" && {
    echo "ERROR: the forwards router has a multi-line data option this script does not know; edit it by hand" >&2; exit 1; }

# ── 3. post-conditions ──────────────────────────────────────────────────────
[ "$(grep -c "^$MACRO = " "$CAND")" = 1 ] || {
    echo "ERROR: $MACRO is not defined exactly once in the candidate" >&2; exit 1; }
awk '/^forwards:/{f=1} f&&/^[ \t]*$/{exit} f' "$CAND" | grep -qE "^[ \t]+(data|condition) = .*eq\{$MACRO\}\{yes\}" || {
    echo "ERROR: the forwards router was not gated" >&2; exit 1; }
[ "$(awk '/^forwards:/{f=1} f&&/^[ \t]*$/{exit} f' "$CAND" | grep -cE '^[ \t]+(data|condition)[ \t]*=')" = 2 ] || {
    echo "ERROR: the forwards router does not have exactly one data and one condition line" >&2; exit 1; }

if cmp -s "$CAND" "$TARGET"; then
    echo "$TARGET is already up to date — nothing to do."
    exit 0
fi

# exim only reads a -C config it trusts: root-owned, not group/world writable.
VDIR=/var/lib/reqad/eximcfg.$$
mkdir -p "$VDIR" && cp "$CAND" "$VDIR/exim.conf" \
  && chown -R root:root "$VDIR" && chmod 755 "$VDIR" && chmod 644 "$VDIR/exim.conf"
VOUT=$(exim -bV -C "$VDIR/exim.conf" 2>&1); VRC=$?
rm -rf "$VDIR"

if [ $VRC -ne 0 ]; then
    echo "ERROR: exim rejected the new config, nothing changed:" >&2
    echo "$VOUT" >&2
    exit 1
fi

cp -a "$TARGET" "$TARGET.bak-fwdspam-$STAMP"
cat "$CAND" > "$TARGET"
echo "Forward spam gate installed in $TARGET ($MACRO = $CUR; backup: $TARGET.bak-fwdspam-$STAMP)"

if [ "$TARGET" = "$LIVE" ]; then
    if systemctl reload exim 2>/dev/null || systemctl restart exim; then
        echo "exim reloaded."
    else
        echo "WARNING: could not reload exim — do it by hand." >&2
        exit 1
    fi
fi
