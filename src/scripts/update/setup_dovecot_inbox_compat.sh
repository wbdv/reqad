#!/bin/bash
# Folder names with the "INBOX." prefix, for mail apps set up on cPanel.
#
# cPanel's Dovecot shows every folder under INBOX: "INBOX.Sent", "INBOX.spam",
# "INBOX.Clients". Reqad shows them at the top: "Sent", "spam", "Clients" (the
# files on disk are the same, ~/.Sent ...). A mail app set up on cPanel keeps
# the old names after a transfer (Outlook's "Root folder path" INBOX, a Sent /
# Drafts / Trash / Junk folder chosen by name, Thunderbird's IMAP server
# directory), so it creates NEW empty folders INBOX.Sent, INBOX.Drafts,
# INBOX.Trash, INBOX.spam and keeps its sent mail, drafts and junk there, apart
# from the real ones - and its junk filter moves mail into the new INBOX.spam.
#
# The fix: a hidden second name space with the prefix "INBOX." for the same
# folders (Dovecot alias_for), in /etc/dovecot/inbox-compat.conf, pulled in by
# an !include_try from local.conf like weak-schemes.conf. "INBOX.Sent" then IS
# "Sent", "INBOX.Clients.2025" IS "Clients.2025"; a plain LIST still shows the
# folders once, at the top, and only a LIST that asks for "INBOX.*" (an app
# with the old root folder) gets the old names. INBOX itself is not affected.
# The special-use flags (\Sent, \Junk...) of the main name space are copied, so
# such an app still finds the right folders, and subscriptions = yes reads the
# same subscriptions file (apps that show only subscribed folders, LSUB
# "INBOX.*", see the folders too; subscribing "INBOX.X" stores "X").
#
# Folders made under INBOX before it was on (on disk ~/.INBOX.Sent) cannot be
# opened once it is on, so turning it on also MERGES them into the folders they
# stand for: INBOX.Sent -> Sent, INBOX.spam -> spam, INBOX.Trash.Junk ->
# Trash.Junk (made when missing). Messages are moved with doveadm (flags kept),
# the old folder is deleted only once it is verifiably empty, and a folder the
# old one was subscribed for is subscribed. While it is on, nothing new can be
# made under INBOX (an app's CREATE INBOX.X makes X), so --apply finds nothing
# more to merge after the first run.
#
# Webmail and apps set up on Reqad are not affected. A side effect: an app that
# makes a folder "under Inbox" now makes it at the top level.
#
# For one mailbox only (to try it with one person first): --on --user=<address>
# writes the name space with "disabled = yes" and gives that mailbox the extra
# field userdb_namespace/inbox_compat/disabled=no on its /etc/dovecot/users
# line (core keeps extra fields when it rewrites a line). Its old folders are
# merged BEFORE the field is set (the userdb field beats doveadm's -o, so they
# could not be reached after). --on without --user later turns it on for all;
# --off removes every field; a field left behind without the name space does
# no harm (checked: logins work).
#
# Folders under INBOX, per mailbox (--layout=inbox --user=A): the mailbox's
# main name space gets the prefix "INBOX." and our alias the prefix "", by two
# more fields on its users line (userdb_namespace/inbox/prefix=INBOX. and
# userdb_namespace/inbox_compat/prefix=, plus the compat field above). Its
# folders are then listed as INBOX.Sent, INBOX.spam... exactly like the server
# it came from showed them, so mail apps keep their copies and settings and
# download nothing again; "Sent" or "spam" (Sieve filters, the panel) still
# reach the same folders through the alias. The files on disk do not change
# (~/.Sent ...), and a folder ~/.INBOX.X is the real folder INBOX.INBOX.X of
# such a mailbox, so it is never merged. --layout=top --user=A takes the fields
# away again (folders at the top; then its ~/.INBOX.* are merged as with --on).
# Changing it for a mailbox whose apps already show the folders makes them
# download everything again under the new names: do it before apps connect.
# While any mailbox has the fields, --off refuses (their plain names would stop
# working).
#
# Modes:
#   --apply       (default, run on every update) keep it current while it is
#                 on (flags of the main name space; for everyone also merge
#                 leftovers); never turns it on
#   --on          turn it on for every mailbox and merge (also by hand on a
#                 server whose mailboxes came from cPanel)
#   --on --user=A only for mailbox A (merges only A's folders)
#   --dry-run     print what --on would merge (with --user=A: only A's)
#   --status      print "compat=<all|users|no>", "users=<mailboxes with the
#                 field>", "layout=<mailboxes with folders under INBOX>" and
#                 "folders=<old INBOX.* folders on disk>"
#   --off         remove the file, the include and every mailbox's field
#                 (merged mail stays merged)
#   --off --user=A  only mailbox A (the file goes too when no mailbox is left)
#   --layout=inbox --user=A  mailbox A lists its folders under INBOX (turns
#                 the name space on for A when it is off; merges nothing)
#   --layout=top --user=A    back to the folders at the top level
#   --no-reload   write and check the config, leave the reload to the caller
#
# Needs the main name space with prefix "" and separator "." (Maildir++, see
# fix_imap_separator.sh); otherwise it changes nothing. Rolls back if doveconf
# rejects the result. No-op when email is disabled or Dovecot is missing.

set -uo pipefail
export LC_ALL=C

INI="/usr/local/reqad/etc/server-software.ini"
CONF="/etc/dovecot/inbox-compat.conf"
LOCAL_CONF="/etc/dovecot/local.conf"
USERS="/etc/dovecot/users"
NS="inbox_compat"
INCLUDE_LINE="!include_try /etc/dovecot/inbox-compat.conf"
INCLUDE_NOTE="# Folder names with the INBOX. prefix of mail apps set up on cPanel (setup_dovecot_inbox_compat.sh)"
LOCK="/run/reqad-inbox-compat.lock"
FIELD="userdb_namespace/${NS}/disabled=no"
# --layout=inbox: the main name space under INBOX., our alias at the top
LAYOUT_FIELD="userdb_namespace/inbox/prefix=INBOX."
LAYOUT_ALIAS="userdb_namespace/${NS}/prefix="

MODE="apply"
RELOAD=1
ONE=""
LAYOUT=""

while [ $# -gt 0 ]; do
    case "$1" in
        --apply)     MODE="apply"; shift ;;
        --on)        MODE="on"; shift ;;
        --dry-run)   MODE="dry"; shift ;;
        --status)    MODE="status"; shift ;;
        --off)       MODE="off"; shift ;;
        --layout=*)  MODE="layout"; LAYOUT="${1#--layout=}"; shift ;;
        --no-reload) RELOAD=0; shift ;;
        --user=*)    ONE="${1#--user=}"; shift ;;
        --help|-h)   sed -n '2,/^set -uo/p' "$0" | sed 's/^# \{0,1\}//; $d'; exit 0 ;;
        *) echo "Unknown option: $1" >&2; exit 2 ;;
    esac
done

if [ "$(id -u)" -ne 0 ]; then
    echo "  This script must be run as root"
    exit 1
fi

if ! command -v doveconf >/dev/null 2>&1 || ! command -v doveadm >/dev/null 2>&1; then
    [ "$MODE" = "status" ] && { echo "compat=no"; echo "users=0"; echo "layout=0"; echo "folders=0"; exit 0; }
    echo "  Dovecot not installed, skipping the INBOX. folder names"
    exit 0
fi

# Mailboxes (address<TAB>home) that have folders under INBOX on disk. Not the
# ones with --layout=inbox: their ~/.INBOX.X is the real folder INBOX.INBOX.X.
users_with_old_folders() {
    [ -r "$USERS" ] || return 0
    awk -F: -v l="$LAYOUT_FIELD" '$1 ~ /@/ && $6 != "" && !index($0, l) { print $1 "\t" $6 }' "$USERS" |
    while IFS=$'\t' read -r addr home; do
        home="${home%/}"
        compgen -G "$home/.INBOX.*" >/dev/null && printf '%s\t%s\n' "$addr" "$home"
    done
}

count_old_folders() {
    local n=0 addr home
    while IFS=$'\t' read -r addr home; do
        n=$((n + $(compgen -G "$home/.INBOX.*" | wc -l)))
    done < <(users_with_old_folders)
    echo "$n"
}

in_force() {
    doveconf -n 2>/dev/null | grep -qE "^namespace ${NS} \{" && echo yes || echo no
}

# all = on for every mailbox, users = only mailboxes with the field, "" = off
conf_scope() {
    [ -f "$CONF" ] || { echo ""; return; }
    grep -qE '^[[:space:]]*disabled[[:space:]]*=[[:space:]]*yes' "$CONF" && echo users || echo all
}

# Mailboxes whose users line carries the field.
field_users() {
    [ -r "$USERS" ] || return 0
    awk -F: -v f="$FIELD" 'index($0, f) && $1 ~ /@/ { print $1 }' "$USERS"
}

# Mailboxes that list their folders under INBOX (--layout=inbox).
layout_users() {
    [ -r "$USERS" ] || return 0
    awk -F: -v f="$LAYOUT_FIELD" 'index($0, f) && $1 ~ /@/ { print $1 }' "$USERS"
}

is_layout_user() {   # address
    [ -r "$USERS" ] || return 1
    awk -F: -v a="$(tr 'A-Z' 'a-z' <<<"$1")" -v f="$LAYOUT_FIELD" \
        'tolower($1) == a && index($0, f) { found = 1 } END { exit !found }' "$USERS"
}

user_line_exists() {   # address
    awk -F: -v a="$(tr 'A-Z' 'a-z' <<<"$1")" 'tolower($1) == a { found = 1 } END { exit !found }' "$USERS"
}

# Add (1) or remove (0) fields on one mailbox's line ("" = every line, only
# with 0); the fields default to the compat field alone. Written through a
# temporary file with the same owner and mode; Dovecot's auth cache is emptied
# so the change counts from the next login (and for doveadm) at once.
users_field() {   # address|"" , 1|0 [, field...]
    local tmp a="$1" on="$2" fields
    shift 2
    [ $# -gt 0 ] || set -- "$FIELD"
    fields="$(printf '%s\n' "$@")"
    tmp="$(mktemp /etc/dovecot/.users.inbox-compat.XXXXXX)" || return 1
    awk -v a="$(tr 'A-Z' 'a-z' <<<"$a")" -v on="$on" -v fl="$fields" '
        BEGIN { nf = split(fl, F, "\n"); while (nf > 0 && F[nf] == "") nf-- }
        function strip(line, f,   i) {
            while ((i = index(line, " " f)) > 0) line = substr(line, 1, i - 1) substr(line, i + 1 + length(f))
            while ((i = index(line, f)) > 0)     line = substr(line, 1, i - 1) substr(line, i + length(f))
            return line
        }
        {
            split($0, p, ":")
            if ((a == "" || tolower(p[1]) == a) && $0 ~ /@/) {
                line = $0
                for (k = 1; k <= nf; k++) line = strip(line, F[k])
                if (on == 1) {
                    n = gsub(/:/, ":", line)
                    while (n < 7) { line = line ":"; n++ }
                    for (k = 1; k <= nf; k++) line = (line ~ /:$/) ? line F[k] : line " " F[k]
                }
                print line; next
            }
            print
        }' "$USERS" > "$tmp" || { rm -f "$tmp"; return 1; }
    if [ "$(wc -l < "$tmp")" -ne "$(wc -l < "$USERS")" ]; then rm -f "$tmp"; return 1; fi
    chown --reference="$USERS" "$tmp" && chmod --reference="$USERS" "$tmp" && mv -f "$tmp" "$USERS" || return 1
    doveadm auth cache flush >/dev/null 2>&1
    return 0
}

if [ "$MODE" = "status" ]; then
    sc="$(conf_scope)"; [ "$(in_force)" = "yes" ] || sc=""
    echo "compat=${sc:-no}"
    echo "users=$(field_users | wc -l)"
    echo "layout=$(layout_users | wc -l)"
    echo "folders=$(count_old_folders)"
    exit 0
fi

if [ "$MODE" = "layout" ]; then
    case "$LAYOUT" in inbox|top) ;; *) echo "  --layout is inbox or top"; exit 2 ;; esac
    [ -n "$ONE" ] || { echo "  --layout needs --user=<address>"; exit 2; }
fi

if [ -n "$ONE" ]; then
    [[ "$ONE" == *@* ]] || { echo "  --user needs a mailbox address"; exit 2; }
    [ -r "$USERS" ] && user_line_exists "$ONE" || { echo "  No mailbox $ONE in $USERS"; exit 1; }
fi

if [ "$MODE" = "apply" ] && [ -f "$INI" ] && grep -qE '^\s*email\s*=\s*0' "$INI"; then
    echo "  Email is disabled, skipping the INBOX. folder names"
    exit 0
fi

exec 9>"$LOCK"
flock -w 600 9 || { echo "  Another run is busy, try again later"; exit 1; }

reload_dovecot() {
    [ "$RELOAD" -eq 1 ] || return 0
    systemctl is-active --quiet dovecot || return 0
    systemctl reload dovecot
}

# Take our lines out of local.conf, and the blank line written before them
# (blank lines at the end of the file).
drop_include() {
    [ -f "$LOCAL_CONF" ] || return 0
    sed -i "\|^${INCLUDE_LINE}\$|d; \|^${INCLUDE_NOTE}\$|d" "$LOCAL_CONF"
    sed -i -e ':a' -e '/^\n*$/{$d;N;ba' -e '}' "$LOCAL_CONF"
}

# The main name space's prefix / separator as Dovecot sees them, without ours.
main_ns_value() {   # setting
    doveconf -n 2>/dev/null | awk -v key="$1" '
        /^namespace inbox \{/ { inns = 1; depth = 0 }
        inns { o = gsub(/\{/, "{"); c = gsub(/\}/, "}"); depth += o - c
               if (depth == 1 && $1 == key && $2 == "=") { sub(/^[^=]*=[ \t]*/, ""); print; exit }
               if (depth <= 0 && c > 0) inns = 0 }'
}

# The compat file's text: the main name space's special-use flags copied.
render_conf() {   # all|users
    echo "# Written by /usr/local/reqad/scripts/update/setup_dovecot_inbox_compat.sh"
    echo "# Mail apps set up on cPanel ask for \"INBOX.Sent\", \"INBOX.spam\"...: the same"
    echo "# folders as \"Sent\", \"spam\". Hidden, so a plain LIST shows each folder once."
    echo "namespace ${NS} {"
    echo "  prefix = INBOX."
    echo "  separator = ."
    echo "  hidden = yes"
    echo "  list = no"
    echo "  subscriptions = yes"
    echo "  alias_for = inbox"
    [ "$1" = "users" ] && echo "  disabled = yes"
    doveconf -n 2>/dev/null | awk '
        /^namespace inbox \{/ { inns = 1; depth = 0 }
        inns {
            o = gsub(/\{/, "{"); c = gsub(/\}/, "}")
            if (depth == 1 && $1 == "mailbox" && o == 1) { name = $0; sub(/^[ \t]*mailbox[ \t]+/, "", name); sub(/[ \t]*\{[ \t]*$/, "", name); su = "" }
            if (depth == 2 && $1 == "special_use") { su = $0; sub(/^[ \t]*/, "", su) }
            depth += o - c
            if (depth == 1 && c > 0 && name != "") { if (su != "") printf "  mailbox %s {\n    %s\n  }\n", name, su; name = "" }
            if (depth <= 0 && c > 0) inns = 0
        }'
    echo "}"
}

# Move one mailbox's old INBOX.* folders into the ones they stand for.
# doveadm runs with our name space switched off, so "INBOX.X" is the old folder.
DOVEADM=(doveadm)
MERGED_FOLDERS=0
MERGED_MSGS=0
PROBLEMS=0

count_in() {  # user, mailbox
    "${DOVEADM[@]}" mailbox status -u "$1" messages "$2" 2>/dev/null | sed -n 's/.*messages=\([0-9]*\).*/\1/p'
}

merge_user() {   # address, apply(0|1)
    local u="$1" apply="$2" src dst n left subs
    # its folders are all under INBOX: there is nothing old to merge
    if is_layout_user "$u"; then
        echo "  $u lists its folders under INBOX (--layout=inbox), nothing to merge"
        return 0
    fi
    subs="$("${DOVEADM[@]}" mailbox list -s -u "$u" 2>/dev/null)"
    # deepest first: children are emptied and deleted before their parent
    while IFS= read -r src; do
        [ -n "$src" ] || continue
        dst="$src"
        while [ "${dst#INBOX.}" != "$dst" ]; do dst="${dst#INBOX.}"; done
        n=$(count_in "$u" "$src")
        [ -n "$n" ] || { echo "  ?? $u: cannot read '$src', left as it is"; PROBLEMS=$((PROBLEMS + 1)); continue; }
        if [ "$apply" -eq 0 ]; then
            echo "  $u: '$src' ($n) -> '$dst'"
            MERGED_FOLDERS=$((MERGED_FOLDERS + 1)); MERGED_MSGS=$((MERGED_MSGS + n))
            continue
        fi
        if [ "$dst" != "INBOX" ] && [ -z "$(count_in "$u" "$dst")" ]; then
            "${DOVEADM[@]}" mailbox create -u "$u" "$dst" >/dev/null 2>&1
        fi
        if [ "$n" -gt 0 ]; then
            if ! "${DOVEADM[@]}" move -u "$u" "$dst" mailbox "$src" all 2>&1; then
                echo "  !! $u: moving '$src' to '$dst' failed, '$src' kept"
                PROBLEMS=$((PROBLEMS + 1)); continue
            fi
        fi
        left=$(count_in "$u" "$src")
        if [ "${left:-1}" != "0" ]; then
            echo "  !! $u: ${left:-?} message(s) still in '$src', folder kept"
            PROBLEMS=$((PROBLEMS + 1)); continue
        fi
        if grep -qxF "$src" <<<"$subs"; then
            "${DOVEADM[@]}" mailbox subscribe -u "$u" "$dst" >/dev/null 2>&1
            "${DOVEADM[@]}" mailbox unsubscribe -u "$u" "$src" >/dev/null 2>&1
        fi
        if "${DOVEADM[@]}" mailbox delete -u "$u" "$src" >/dev/null 2>&1; then
            echo "  $u: '$src' ($n) merged into '$dst'"
            MERGED_FOLDERS=$((MERGED_FOLDERS + 1)); MERGED_MSGS=$((MERGED_MSGS + n))
        else
            echo "  !! $u: '$src' is empty but could not be deleted"
            PROBLEMS=$((PROBLEMS + 1))
        fi
    done < <("${DOVEADM[@]}" mailbox list -u "$u" 'INBOX.*' 2>/dev/null |
             awk -F. '{ print NF "\t" $0 }' | sort -t$'\t' -k1,1nr | cut -f2-)
}

set_doveadm() {
    if [ "$(in_force)" = "yes" ] && [ "$(conf_scope)" = "all" ]; then
        DOVEADM=(doveadm -o "namespace/${NS}/disabled=yes")
    else
        DOVEADM=(doveadm)        # off, or only for mailboxes with the field
    fi
}

merge_all() {   # apply(0|1) [address]
    local addr home
    set_doveadm
    if [ -n "${2:-}" ]; then
        merge_user "$2" "$1"
    else
        while IFS=$'\t' read -r addr home; do
            merge_user "$addr" "$1"
        done < <(users_with_old_folders)
    fi
    if [ "$1" -eq 1 ]; then
        [ "$MERGED_FOLDERS" -gt 0 ] && echo "  Merged $MERGED_FOLDERS old INBOX. folder(s), $MERGED_MSGS message(s)"
    else
        echo "  Would merge $MERGED_FOLDERS old INBOX. folder(s), $MERGED_MSGS message(s)"
    fi
    [ "$PROBLEMS" -gt 0 ] && echo "  Needs a look: $PROBLEMS folder(s)"
    return 0
}

if [ "$MODE" = "dry" ]; then
    echo "  DRY RUN, nothing is changed"
    merge_all 0 "$ONE"
    exit 0
fi

BACKUP_LOCAL="$(mktemp)"
BACKUP_CONF="$(mktemp)"
NEW_CONF="$(mktemp)"
trap 'rm -f "$BACKUP_LOCAL" "$BACKUP_CONF" "$NEW_CONF"' EXIT
HAD_CONF=0
[ -f "$LOCAL_CONF" ] && cp -a "$LOCAL_CONF" "$BACKUP_LOCAL"
[ -f "$CONF" ] && { cp -a "$CONF" "$BACKUP_CONF"; HAD_CONF=1; }

rollback() {
    [ -f "$LOCAL_CONF" ] && cp -a "$BACKUP_LOCAL" "$LOCAL_CONF"
    if [ "$HAD_CONF" -eq 1 ]; then cp -a "$BACKUP_CONF" "$CONF"; else rm -f "$CONF"; fi
}

if [ "$MODE" = "off" ] && [ -n "$ONE" ] && is_layout_user "$ONE"; then
    echo "  $ONE lists its folders under INBOX (--layout=inbox): without the name space"
    echo "  its plain folder names (\"spam\", \"Sent\") stop working. Run --layout=top --user=$ONE first."
    exit 1
fi
if [ "$MODE" = "off" ] && [ -z "$ONE" ] && [ -n "$(layout_users)" ]; then
    echo "  $(layout_users | wc -l) mailbox(es) list their folders under INBOX (--layout=inbox):"
    echo "  without the name space their plain folder names (\"spam\", \"Sent\") stop working."
    echo "  Run --layout=top --user=<address> for each first:"
    layout_users | sed 's/^/    /'
    exit 1
fi

if [ "$MODE" = "off" ] && [ -n "$ONE" ]; then
    users_field "$ONE" 0 || { echo "  ERROR: could not write $USERS"; exit 1; }
    echo "  INBOX. folder names off for $ONE (from its next login)"
    if [ "$(conf_scope)" = "users" ] && [ -z "$(field_users)" ]; then
        drop_include; rm -f "$CONF"
        doveconf -n >/dev/null 2>&1 || { rollback; echo "  ERROR: doveconf rejected the change, put back"; exit 1; }
        reload_dovecot || { echo "  ERROR: Dovecot did not reload"; exit 1; }
        echo "  No mailbox has them any more, the name space is removed"
    fi
    exit 0
fi

if [ "$MODE" = "off" ]; then
    [ -n "$(field_users)" ] && { users_field "" 0 || { echo "  ERROR: could not write $USERS"; exit 1; }; }
    [ -f "$CONF" ] || grep -qxF "$INCLUDE_LINE" "$LOCAL_CONF" 2>/dev/null || { echo "  INBOX. folder names were not on"; exit 0; }
    drop_include
    rm -f "$CONF"
    if ! doveconf -n >/dev/null 2>&1; then
        rollback; echo "  ERROR: doveconf rejected the change, put back"; exit 1
    fi
    reload_dovecot || { echo "  ERROR: Dovecot did not reload"; exit 1; }
    echo "  INBOX. folder names are off (merged mail stays where it is)"
    exit 0
fi

# --layout=top: the fields go, then it is --on for that mailbox (its apps may
# still ask for INBOX.Sent; folders made under INBOX since are merged)
if [ "$MODE" = "layout" ] && [ "$LAYOUT" = "top" ]; then
    if ! is_layout_user "$ONE"; then
        echo "  $ONE already lists its folders at the top"
        exit 0
    fi
    users_field "$ONE" 0 "$LAYOUT_FIELD" "$LAYOUT_ALIAS" "$FIELD" || { echo "  ERROR: could not write $USERS"; exit 1; }
    echo "  $ONE lists its folders at the top again (from its next login)"
    MODE="on"
fi

# --on for one mailbox that lists its folders under INBOX: it has the name
# space already, and its INBOX.* are its real folders (never merged)
if [ "$MODE" = "on" ] && [ -n "$ONE" ] && is_layout_user "$ONE"; then
    echo "  $ONE lists its folders under INBOX (--layout=inbox), the INBOX. names work for it already"
    exit 0
fi

# --apply / --on / --layout=inbox
if [ "$MODE" = "apply" ] && [ ! -f "$CONF" ]; then
    exit 0                       # off, and only --on turns it on
fi
if [ ! -f "$LOCAL_CONF" ]; then
    echo "  $LOCAL_CONF missing, the INBOX. folder names are left off"
    exit 0
fi

# Work out the main name space without ours in the way.
drop_include
prefix="$(main_ns_value prefix)"
sep="$(main_ns_value separator)"
if [ -n "$prefix" ] || [ "$sep" != "." ]; then
    rollback
    echo "  The main mail name space has prefix '${prefix}' and separator '${sep:-?}'; INBOX. folder names need '' and '.' (fix_imap_separator.sh). Not changed."
    exit 1
fi
OLD_SCOPE="$(conf_scope)"
if [ "$MODE" = "apply" ]; then SCOPE="$OLD_SCOPE"
elif [ -n "$ONE" ] && [ "$OLD_SCOPE" != "all" ]; then SCOPE="users"
else SCOPE="all"; fi
render_conf "$SCOPE" > "$NEW_CONF"
rollback                         # back to the state before, then decide

if [ -f "$CONF" ] && cmp -s "$NEW_CONF" "$CONF" && grep -qxF "$INCLUDE_LINE" "$LOCAL_CONF"; then
    : # already current
else
    drop_include
    cp "$NEW_CONF" "$CONF"
    chmod 0644 "$CONF"
    if [ -s "$LOCAL_CONF" ] && [ -n "$(tail -n1 "$LOCAL_CONF")" ]; then
        echo >> "$LOCAL_CONF"
    fi
    printf '%s\n%s\n' "$INCLUDE_NOTE" "$INCLUDE_LINE" >> "$LOCAL_CONF"
    if ! doveconf -n >/dev/null 2>&1 || [ "$(in_force)" != "yes" ]; then
        rollback; echo "  ERROR: doveconf rejected the change, put back"; exit 1
    fi
    reload_dovecot || { rollback; reload_dovecot; echo "  ERROR: Dovecot did not reload, put back"; exit 1; }
    if [ "$SCOPE" = "all" ]; then echo "  INBOX. folder names on for every mailbox (mail apps set up on cPanel)"
    else echo "  INBOX. name space ready, on only for mailboxes with the field"; fi
fi

# --layout=inbox: the name space is in force now (for every mailbox or only
# for some); the mailbox gets the fields. Nothing is merged.
if [ "$MODE" = "layout" ]; then
    was=0; is_layout_user "$ONE" && was=1
    users_field "$ONE" 1 "$FIELD" "$LAYOUT_FIELD" "$LAYOUT_ALIAS" || { echo "  ERROR: could not write $USERS"; exit 1; }
    if [ "$was" -eq 1 ]; then echo "  $ONE already lists its folders under INBOX"
    else echo "  $ONE lists its folders under INBOX (INBOX.Sent, INBOX.spam...) from its next login"; fi
    exit 0
fi

if [ "$SCOPE" = "users" ]; then
    [ "$MODE" = "apply" ] && exit 0      # other mailboxes' INBOX.* are theirs
    # Merge first, then set the field. A mail app could make a new INBOX.X in
    # between; then take the field off again and merge once more.
    for try in 1 2 3; do
        merge_all 1 "$ONE"
        users_field "$ONE" 1 || { echo "  ERROR: could not write $USERS"; exit 1; }
        home="$(awk -F: -v a="$(tr 'A-Z' 'a-z' <<<"$ONE")" 'tolower($1) == a { print $6; exit }' "$USERS")"
        compgen -G "${home%/}/.INBOX.*" >/dev/null || { echo "  INBOX. folder names on for $ONE (from its next login)"; exit 0; }
        users_field "$ONE" 0
    done
    echo "  !! $ONE still has folders under INBOX, left off for it"
    exit 1
fi

[ -n "$ONE" ] && echo "  (on for every mailbox already, $ONE included)"
# On for all from here: nothing new can be made under INBOX, so merging now is final.
merge_all 1
exit 0
