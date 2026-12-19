#!/bin/bash
# Make Email > SpamAssassin > "Subject tag" change the subject of spam.
#
# The tag is saved as `rewrite_header Subject <tag>` in
# /etc/mail/spamassassin/local.cf, but SpamAssassin's own rewrite never reaches
# the message: exim's `spam =` check only asks spamd for the score and keeps
# the original message. So the tag is applied by exim in two steps:
#
#  1. The spam check in acl_check_data (setup_spam_score_logging.sh) adds
#     `X-Spam-Subject: <tag> <subject>` to spam, only while
#     /etc/exim/spam_subject_tag exists. This script writes that file from
#     local.cf (_SCORE_ in the tag becomes the score), or removes it when no
#     tag is set.
#  2. A block at the top of /etc/exim/system_filter replaces the Subject with
#     X-Spam-Subject. It must come before `if not first_delivery ... finish`:
#     header changes a system filter makes last only for one delivery attempt,
#     so a message delivered on a retry would keep its old subject.
#
# Forged X-Spam-Subject headers from outside are removed by the same ACL
# before the scan, so a sender cannot set someone's subject this way.
#
# Runs on every update (post-install) and after the SpamAssassin page saves.
# No restart needed: exim reads the tag file and the filter for each message.
#
# Usage: bash /usr/local/reqad/scripts/update/setup_spam_subject_tag.sh [--quiet]

set -u
export LC_ALL=C

LOCALCF=/etc/mail/spamassassin/local.cf
TAGFILE=/etc/exim/spam_subject_tag
EXIMCONF=/etc/exim/exim.conf
QUIET=0
[ "${1:-}" = "--quiet" ] && QUIET=1
say() { [ $QUIET -eq 1 ] || echo "$@"; }

[ "$(id -u)" -eq 0 ] || { echo "ERROR: must run as root" >&2; exit 1; }
[ -d /etc/exim ] || { say "No /etc/exim — nothing to do."; exit 0; }

# 1. The tag: the first uncommented `rewrite_header Subject` line, as the panel
#    reads it. Printable ASCII only (it goes into a mail header as it is).
TAG=''
if [ -f "$LOCALCF" ]; then
    TAG=$(sed -n 's/^rewrite_header[ \t]\+[Ss]ubject[ \t]\+//p' "$LOCALCF" | head -1 | sed 's/[ \t]*$//')
fi
if [ -n "$TAG" ] && ! printf '%s' "$TAG" | grep -qx '[[:print:]]\{1,100\}'; then
    echo "WARNING: subject tag in $LOCALCF is not plain text (or too long) — not used." >&2
    TAG=''
fi

if [ -z "$TAG" ]; then
    if [ -e "$TAGFILE" ]; then rm -f "$TAGFILE"; say "Subject tag off: removed $TAGFILE."; fi
else
    if [ ! -f "$TAGFILE" ] || [ "$(cat "$TAGFILE")" != "$TAG" ]; then
        T=$(mktemp /etc/exim/.spam_subject_tag.XXXXXX) || exit 1
        printf '%s' "$TAG" > "$T" && chmod 644 "$T" && chown root:root "$T" && mv -f "$T" "$TAGFILE"
        say "Subject tag set: '$TAG' ($TAGFILE)."
    fi
fi

# 2. The system filter block, only when exim uses this filter file.
FILTER=$(sed -n 's/^system_filter[ \t]*=[ \t]*//p' "$EXIMCONF" 2>/dev/null | head -1)
if [ -z "$FILTER" ]; then
    say "exim has no system filter — the tag cannot be applied (spam check headers only)."
    exit 0
fi
[ -f "$FILTER" ] || : > "$FILTER"

if head -1 "$FILTER" | grep -qi '^#[[:space:]]*sieve filter'; then
    echo "WARNING: $FILTER is a Sieve filter — subject tag block not added." >&2
    exit 0
fi

BEGIN='# BEGIN reqad-spam-subject'
END='# END reqad-spam-subject'
BLOCK=$(mktemp) && CAND=$(mktemp) || exit 1
trap 'rm -f "$BLOCK" "$CAND"' EXIT
cat > "$BLOCK" <<'EOF'
# BEGIN reqad-spam-subject (scripts/update/setup_spam_subject_tag.sh)
# Spam gets the subject tag (Email > SpamAssassin > Subject tag): the spam
# check adds X-Spam-Subject only while a tag is set. Kept above
# "if not first_delivery": changes made here last one delivery attempt.
if "${if def:header_X-Spam-Subject: {there}}" is there
then
  headers remove Subject
  headers add "Subject:$rh_X-Spam-Subject:"
  headers remove X-Spam-Subject
endif
# END reqad-spam-subject
EOF

if grep -qF "$BEGIN" "$FILTER"; then
    # Ours already: bring it to the current text where it is.
    awk -v b="$BEGIN" -v e="$END" -v bf="$BLOCK" '
      index($0, b) == 1 { while ((getline l < bf) > 0) print l; close(bf); skip = 1; next }
      skip && index($0, e) == 1 { skip = 0; next }
      skip { next }
      { print }
    ' "$FILTER" > "$CAND"
elif grep -qF 'rh_X-Spam-Subject:' "$FILTER"; then
    say "$FILTER already has a hand-written X-Spam-Subject block — left as it is."
    exit 0
else
    # At the top; after a "# Exim filter" first line when there is one.
    if head -1 "$FILTER" | grep -qi '^#[[:space:]]*exim filter'; then
        { head -1 "$FILTER"; echo; cat "$BLOCK"; tail -n +2 "$FILTER"; } > "$CAND"
    else
        { cat "$BLOCK"; echo; cat "$FILTER"; } > "$CAND"
    fi
fi

cmp -s "$CAND" "$FILTER" && { say "$FILTER is up to date."; exit 0; }

# Test the new filter on a sample spam message before it goes live.
SAMPLE=$(mktemp) || exit 1
printf 'From: test@example.com\nTo: test@example.com\nSubject: hello\nX-Spam-Subject: [SPAM] hello\n\nbody\n' > "$SAMPLE"
OUT=$(exim -bF "$CAND" -f test@example.com < "$SAMPLE" 2>&1); RC=$?
rm -f "$SAMPLE"
if [ $RC -ne 0 ] || echo "$OUT" | grep -qi 'error'; then
    echo "ERROR: exim rejected the new system filter, nothing changed:" >&2
    echo "$OUT" >&2
    exit 1
fi

cp -a "$FILTER" "$FILTER.bak-spamsubject-$(date +%Y%m%d-%H%M%S)"
cat "$CAND" > "$FILTER"
say "Added the subject tag block to $FILTER."

grep -q 'spam_subject_tag' "$EXIMCONF" \
    || say "Note: the spam check in $EXIMCONF does not read $TAGFILE yet — run setup_spam_score_logging.sh."
exit 0
