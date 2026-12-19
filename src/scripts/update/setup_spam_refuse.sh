#!/bin/bash
# Refuse inbound mail over a server-wide spam score, with the limit set from the
# panel (Email > Exim > Settings > Spam).
#
# acl_check_data has always carried a stock rule that refuses mail SpamAssassin
# scored too high, with the limit written into it as a number in tenths:
#
#   deny    condition = ${if >{$spam_score_int}{150} {1}}
#
# 150 = 15 points on most servers, but some were edited by hand (200). This
# turns that number into the macro REQAD_SPAM_REFUSE (whole points, 0 = never
# refuse), a plain column-zero `NAME = value` line the panel edits through the
# ordinary settings path. The current limit is carried over: an existing macro
# value is kept, else the number in the old rule becomes the macro, else 15.
#
# Refusing (550 after DATA) beats deleting after acceptance: the sending server
# keeps the message and tells its sender, so a real message scored wrongly is
# never lost without anyone knowing, and nothing bounces to a forged sender.
# Each refusal is in main.log as "rejected after DATA: Your message scored ...".
# Mail between the account's own threshold and this limit is accepted and filed
# as spam (setup_forward_spam_gate.sh decides where forwarded spam goes).
# A sender on an account's allow list gets -100 from SpamAssassin, so it is
# never refused here.
#
# If the rule is missing it is added after the "detected message as NOT spam"
# block written by setup_spam_score_logging.sh; without that block too, the
# config is not one of ours and nothing is changed.
#
# Idempotent, splices on content rather than line numbers, and validates the
# result with `exim -bV -C` on a root-owned scratch copy before installing it.
#
# Usage:  bash /usr/local/reqad/scripts/update/setup_spam_refuse.sh [exim.conf]
#         (no argument = /etc/exim/exim.conf, and exim is reloaded on success)

set -u
export LC_ALL=C

LIVE=/etc/exim/exim.conf
TARGET=${1:-$LIVE}
STAMP=$(date +%Y%m%d-%H%M%S)
MACRO=REQAD_SPAM_REFUSE
DEFAULT=15

[ "$(id -u)" -eq 0 ] || { echo "ERROR: must run as root" >&2; exit 1; }
[ -f "$TARGET" ] || { echo "ERROR: $TARGET not found" >&2; exit 1; }

# Only an exim.conf that scans for spam has anything to refuse.
grep -qE '^[[:space:]]+(warn|deny|accept)[[:space:]]+spam[[:space:]]*=' "$TARGET" || {
    echo "No spam scanning in $TARGET — nothing to do."; exit 0; }

CAND=$(mktemp) || exit 1
trap 'rm -f "$CAND" "$CAND.new"' EXIT

# ── the limit to keep ───────────────────────────────────────────────────────
CUR=$(sed -n "s/^$MACRO[ \t]*=[ \t]*//p" "$TARGET" | head -1 | tr -d ' \t')
if ! [[ "$CUR" =~ ^[0-9]{1,3}$ ]]; then
    OLD=$(grep -E '^[ \t]+deny[ \t]+condition[ \t]*=.*\$spam_score_int' "$TARGET" \
          | sed -n 's/.*{\$spam_score_int}{\([0-9][0-9]*\)}.*/\1/p' | head -1)
    if [ -n "$OLD" ]; then CUR=$(( (OLD + 5) / 10 )); else CUR=$DEFAULT; fi
fi
CUR=$((10#$CUR))

# ── 1. the macro, in its own marker block, before the first `begin` ─────────
# Rebuilt every run (with the blank line after it, so a re-run is
# byte-identical). A bare line the panel may have written is removed too: exim
# refuses a macro defined twice.
perl -0777 -pe '
  my $n = 0;
  s/^\#\#\# --- Reqad managed \(spam-refuse\) --- \#\#\#\n.*?^\#\#\# --- end Reqad managed \(spam-refuse\) --- \#\#\#\n\n?/$n++ ? "" : "\@\@REQAD_MACRO_BLOCK\@\@\n"/gmse;
  s/^REQAD_SPAM_REFUSE[ \t]*=.*\n//gm;
' "$TARGET" > "$CAND" || { echo "ERROR: strip failed" >&2; exit 1; }

BEGIN_AT=$(grep -nE '^begin[[:space:]]+[a-z]+' "$CAND" | head -1 | cut -d: -f1)
[ -n "$BEGIN_AT" ] || { echo "ERROR: no 'begin' section in $TARGET" >&2; exit 1; }

BLOCK="### --- Reqad managed (spam-refuse) --- ###
# Inbound mail scoring over this many spam points is refused (550); 0 = never.
# Edited from the panel: Email > Exim > Settings > Spam.
$MACRO = $CUR
### --- end Reqad managed (spam-refuse) --- ###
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

# ── 2. the deny rule ────────────────────────────────────────────────────────
# The condition line is rewritten in place (its message lines stay as they are);
# the stock comment above it ("greater than ten", which it never was) and our
# own comment are replaced by one comment. The {1}{0} ending matters: a bare
# ${if} gives "true" or "", and an empty macro would make `>` an error that
# defers every message, which is why the panel never writes an empty value.
perl -0777 -i -pe '
  my $cond = q[  deny    condition = ${if and{{>{REQAD_SPAM_REFUSE}{0}}{>{$spam_score_int}{${eval:REQAD_SPAM_REFUSE*10}}}}{1}{0}}];
  my $note = "  # Reqad: refuse mail scoring over REQAD_SPAM_REFUSE points (0 = never).\n";
  s/^[ \t]*\# And reject if the SpamAssassin score is greater than ten[ \t]*\n(?:[ \t]*\n)?//m;
  s/^[ \t]*\# Reqad: refuse mail scoring over REQAD_SPAM_REFUSE.*\n//mg;
  s/^[ \t]+deny[ \t]+condition[ \t]*=.*\$spam_score_int.*$/$note$cond/m;
' "$CAND" || { echo "ERROR: rule rewrite failed" >&2; exit 1; }

if ! grep -qE "^[ \t]+deny[ \t]+condition = .*$MACRO" "$CAND"; then
    ANCHOR=$(grep -nE '^ +log_message = SpamAssassin as .* detected message as NOT spam' "$CAND" | head -1 | cut -d: -f1)
    [ -n "$ANCHOR" ] || {
        echo "No spam refuse rule and no Reqad spam block in $TARGET — nothing changed."; exit 0; }
    awk -v at="$ANCHOR" '
      { print }
      NR == at {
        print ""
        print "  # Reqad: refuse mail scoring over REQAD_SPAM_REFUSE points (0 = never)."
        print "  deny    condition = ${if and{{>{REQAD_SPAM_REFUSE}{0}}{>{$spam_score_int}{${eval:REQAD_SPAM_REFUSE*10}}}}{1}{0}}"
        print "          message   = Your message scored $spam_score SpamAssassin points and was refused as spam."
      }
    ' "$CAND" > "$CAND.new" && mv "$CAND.new" "$CAND"
fi

# ── 3. post-conditions ──────────────────────────────────────────────────────
[ "$(grep -c "^$MACRO = " "$CAND")" = 1 ] || {
    echo "ERROR: $MACRO is not defined exactly once in the candidate" >&2; exit 1; }
[ "$(grep -cE '^[ \t]+deny[ \t]+condition[ \t]*=.*\$spam_score_int' "$CAND")" = 1 ] || {
    echo "ERROR: expected exactly one spam score deny rule" >&2; exit 1; }
grep -qE "^[ \t]+deny[ \t]+condition = .*$MACRO" "$CAND" || {
    echo "ERROR: the deny rule does not read $MACRO" >&2; exit 1; }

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

cp -a "$TARGET" "$TARGET.bak-spamrefuse-$STAMP"
cat "$CAND" > "$TARGET"
echo "Spam refuse limit installed in $TARGET ($MACRO = $CUR; backup: $TARGET.bak-spamrefuse-$STAMP)"

if [ "$TARGET" = "$LIVE" ]; then
    if systemctl reload exim 2>/dev/null || systemctl restart exim; then
        echo "exim reloaded."
    else
        echo "WARNING: could not reload exim — do it by hand." >&2
        exit 1
    fi
fi
