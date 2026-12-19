#!/bin/bash
# Full-server remote backup: every account streamed one by one to a backup
# server over ssh, nothing large ever spooled on this disk.
#
# The panel's backup.sh writes a tarball into ~/backup and the admin downloads
# it. That does not scale to a nightly full-server run: a box with 200 GB of
# homedirs needs 200 GB of free space to back up 200 GB. This script instead
# pipes tar straight into ssh, the way the cPanel nightly does, so the only
# thing that touches local disk is the small per-account metadata staging tree
# (config, ssl, meta, dns, email, and database dumps below --db-max-mb).
#
# It does NOT reimplement what goes into an account backup: it calls
#   backup.sh <user> -w -m -d --stage-only <dir> --db-max-mb <N>
# and tars that staged tree together with /home/<user> into the pipe, so the
# archive that lands on the backup server is byte-for-byte the layout restore.sh
# already understands (a single root folder backup-<user>/).
#
# Databases at or over --db-max-mb are left out of that archive and dumped
# straight into their own ssh pipe (databases/<user>/<db>.sql.gz). Their
# CREATE DATABASE and their grants still ride inside the account archive, so a
# restore rebuilds the empty database and only the data is piped back in.
#
# What an account archive leaves out (Backup page > Exclusions): filesystems
# mounted inside the home directory (sshfs, NFS, another disk), the rules with
# scope "nightly" or "both", and folders holding a .nobackup file. backup.sh
# works that out (via backup_excludes.sh) and records it as excludes.txt in
# the archive and as "excl" lines in the .index. --dry-run lists it per account.
#
# Remote layout (dated directories straight in the ssh user's home by default,
# since a per-server backup account already isolates this host; --dest adds a
# prefix where one account holds several servers):
#
#   <dest>/<YYYY-MM-DD>/
#       system/system_files.tar.gz    /etc, cron spool, rpm db, root ssh keys, pdns
#       system/reqad-server.tar.gz    panel db, sieve tree, defines.php, ini
#       accounts/<user>.tar.gz        full account, restore.sh-compatible
#       databases/<user>/<db>.sql.gz  only databases >= --db-max-mb
#       MANIFEST.txt
#
# Usage:
#   backup_remote.sh [options]
#     --user U          back up only this account (repeatable)
#     --dest PATH       remote directory holding the dated backup dirs (default:
#                       the ssh user's home; relative unless it starts with /)
#     --db-max-mb N     stream databases >= N MB separately (default 1024, 0=off)
#     --max-load N      refuse to start when the 1-min load is >= N (default 30)
#     --cool-load N     pause between accounts while load is >= N (default 8)
#     --min-free-kb N   require N KB free on the backup server (default: as much
#                       as /home currently uses)
#     --keep N          after a successful run, prune the dated directories under
#                       <dest> to the N-rung ladder (1-9: newest days, 1st/15th
#                       of this and past months — see rotation_keep below)
#                       (default: keep everything)
#     --no-system       skip the system/ bundles
#     --no-db           skip databases entirely
#     --mail ADDR       email a report to ADDR when the run fails
#                       Without it the report goes to the contact email on the
#                       panel's Settings page, unless "Notify on errors" was
#                       switched off in the Nightly backup modal.
#     --notify          mail the contact email even when that switch is off
#     --no-notify       do not mail the contact email (manual test runs)
#     --host / --port / --ssh-user / --key    override the defines.php settings
#     --dry-run         show what would run, transfer nothing
#
# Connection settings default to the ones the panel already stores in
# public_html/defines.php ($backup_server, $backup_user, $backup_sshport,
# $backup_sshkey) — the same ones the Backup DB page uses.
#
# Cron (nightly at 02:15):
#   15 2 * * * root /usr/local/reqad/scripts/backup_remote.sh >> /usr/local/reqad/log/backup_remote.log 2>&1

set -u
export LC_ALL=C

REQAD=/usr/local/reqad
DEFINES="${REQAD}/public_html/defines.php"
# stock EL sqlite (what install-el*.sh actually installs — /usr/local/bin/sqlite3
# is a hand-built binary that exists on some boxes and not others). -init
# /dev/null ignores ~/.sqliterc, whose ".mode box" is both newer than EL8's
# 3.26 and wrong for output this script parses; -noheader -list pins the format.
SQLITE="/usr/bin/sqlite3 -init /dev/null -batch -noheader -list"
DB_FILE="${REQAD}/db/reqad.db"
MYSQL='mysql --defaults-extra-file=/root/.my.cnf'
MYSQLDUMP='/usr/bin/mysqldump --defaults-extra-file=/root/.my.cnf'
[ -x /usr/bin/mariadb-dump ] && MYSQLDUMP='/usr/bin/mariadb-dump --defaults-extra-file=/root/.my.cnf'
LOCK=/var/run/reqad-backup-remote.lock
HOST_SHORT=$(hostname -s)
DATE=$(date -I)

# pigz keeps the compression off the critical path on a multi-core box; plain
# gzip is a drop-in when it is not installed. --rsyncable costs a little ratio
# and makes consecutive nightly archives dedup/rsync well on the backup server.
if [ -x /usr/bin/pigz ]; then
    GZIP='/usr/bin/pigz --processes 4 --blocksize 4096 --rsyncable'
else
    GZIP='/usr/bin/gzip --rsyncable'
fi

# ─── defaults, then settings table, then defines.php, then flags ────────────
# The panel's Backup page writes these into the settings table (like the DNS API
# tokens). defines.php is the older home — the panel has never written it, and an
# RPM update never rewrites it, so an install that predates that page still has
# its credentials only there. Settings win; defines.php fills what they leave empty.
SSH_HOST=''; SSH_USER=''; SSH_PORT=''; SSH_KEY=''; DEST_CFG=''; DBMAX_CFG=''
if [ -r "${DB_FILE}" ]; then
    setting() { ${SQLITE} "${DB_FILE}" "SELECT value FROM settings WHERE name='$1'" 2>/dev/null; }
    SSH_HOST=$(setting backup-remote-host)
    SSH_USER=$(setting backup-remote-user)
    SSH_PORT=$(setting backup-remote-port)
    SSH_KEY=$(setting backup-remote-key)
    DEST_CFG=$(setting backup-remote-dest)
    DBMAX_CFG=$(setting backup-remote-dbmax)
fi
# defines.php is PHP, so read it with sed rather than sourcing it
if [ -r "${DEFINES}" ]; then
    php_var() { sed -n "s/^[[:space:]]*\\\$$1[[:space:]]*=[[:space:]]*['\"]\([^'\"]*\)['\"].*/\1/p" "${DEFINES}" | tail -1; }
    [ -n "${SSH_USER}" ] || SSH_USER=$(php_var backup_user)
    [ -n "${SSH_HOST}" ] || SSH_HOST=$(php_var backup_server)
    [ -n "${SSH_PORT}" ] || SSH_PORT=$(php_var backup_sshport)
    [ -n "${SSH_KEY}" ]  || SSH_KEY=$(php_var backup_sshkey)
fi
[ -n "${SSH_PORT}" ] || SSH_PORT=22

DEST="${DEST_CFG}"
# the Backup page's "stream databases larger than" (MB); --db-max-mb wins
DB_MAX_MB=1024
[[ "${DBMAX_CFG}" =~ ^[0-9]+$ ]] && DB_MAX_MB=${DBMAX_CFG}
MAX_LOAD=30
COOL_LOAD=8
MIN_FREE_KB=''
KEEP=0
DO_SYSTEM=1
DO_DB=1
MAILTO=''
NOTIFY=''   # '' = the panel setting decides, 1 = --notify, 0 = --no-notify
DRY=0
ONLY_USERS=()
STAGE_BASE=/var/tmp/reqad-backup

while [ $# -gt 0 ]; do
    case "$1" in
        --user)        ONLY_USERS+=("$2"); shift 2 ;;
        --dest)        DEST="$2"; shift 2 ;;
        --db-max-mb)   DB_MAX_MB="$2"; shift 2 ;;
        --max-load)    MAX_LOAD="$2"; shift 2 ;;
        --cool-load)   COOL_LOAD="$2"; shift 2 ;;
        --min-free-kb) MIN_FREE_KB="$2"; shift 2 ;;
        --keep)        KEEP="$2"; shift 2 ;;
        --no-system)   DO_SYSTEM=0; shift ;;
        --no-db)       DO_DB=0; shift ;;
        --mail)        MAILTO="$2"; shift 2 ;;
        --notify)      NOTIFY=1; shift ;;
        --no-notify)   NOTIFY=0; shift ;;
        --host)        SSH_HOST="$2"; shift 2 ;;
        --port)        SSH_PORT="$2"; shift 2 ;;
        --ssh-user)    SSH_USER="$2"; shift 2 ;;
        --key)         SSH_KEY="$2"; shift 2 ;;
        --stage-dir)   STAGE_BASE="$2"; shift 2 ;;
        --dry-run)     DRY=1; shift ;;
        -h|--help)     sed -n '2,68p' "$0"; exit 0 ;;
        *) echo "unknown option: $1" >&2; exit 2 ;;
    esac
done

[[ "${KEEP}" =~ ^[0-9]+$ ]] || { echo "--keep needs a number, got: ${KEEP}" >&2; exit 2; }

# No --dest: the dated directories live directly in the ssh user's home, which
# is what a dedicated per-server backup account gives you already.
if [ -n "${DEST}" ]; then
    REMOTE_DIR="${DEST}/${DATE}"
else
    REMOTE_DIR="${DATE}"
fi
[ -n "${SSH_PORT}" ] || SSH_PORT=22

log()  { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*"; }

# ─── retention ladder ───────────────────────────────────────────────────────
# --keep N keeps the first N rungs, so every step up buys exactly one more
# backup (when the rungs do not overlap):
#   1-2  the newest 1-2 backups          6  + the 3rd newest
#   3    + 1st of this month             7  + 15th of last month
#   4    + 15th of this month            8  + the 4th newest
#   5    + 1st of last month             9  + 1st of the month before last
# "1st"/"15th" mean the earliest clean backup (MANIFEST says failed: none) in
# days 1-14 / 15-31 of that month, so a failed or missed run on the 1st hands
# the slot to the 2nd instead of leaving the month with nothing. Once picked it
# stays picked: no later backup in the window can be earlier. A window with no
# clean backup at all falls back to its earliest backup of any kind.
KEEP_LADDER=( recent:1 recent:2 month:0:01 month:0:15 month:1:01 recent:3 month:1:15 recent:4 month:2:01 )

rotation_keep() {   # $1 = N, $2 = today (YYYY-MM-DD); stdin "<date> ok|bad"; prints dates to keep
    local n=$1 today=$2 lines slot kind a b ym from to win pick recent=0
    lines=$(grep -E '^20[0-9]{2}-[0-9]{2}-[0-9]{2} (ok|bad)$' | sort)
    for slot in "${KEEP_LADDER[@]:0:$n}"; do
        IFS=: read -r kind a b <<< "${slot}"
        if [ "${kind}" = recent ]; then
            recent=${a}
            continue
        fi
        ym=$(date -d "${today:0:7}-01 -${a} month" +%Y-%m)
        if [ "${b}" = 01 ]; then from=${ym}-01; to=${ym}-14; else from=${ym}-15; to=${ym}-31; fi
        win=$(echo "${lines}" | awk -v f="${from}" -v t="${to}" -v d="${today}" '$1>=f && $1<=t && $1<=d')
        pick=$(echo "${win}" | awk '$2=="ok"{print $1; exit}')
        [ -n "${pick}" ] || pick=$(echo "${win}" | awk 'NF{print $1; exit}')
        [ -n "${pick}" ] && echo "${pick}"
    done
    [ "${recent}" -gt 0 ] && echo "${lines}" | awk -v d="${today}" 'NF && $1<=d{print $1}' | tail -n "${recent}"
    return 0
}
die()  { log "ERROR: $*"; notify "backup aborted" "$*"; exit 1; }

# Failure mail goes to the Settings contact email by default. The switch in the
# Nightly backup modal is read here rather than written into the cron line, so
# a schedule saved before the switch existed notifies too, and a new contact
# email needs no re-save. backup-remote-notify is '0' only once someone has
# switched it off; a missing row means on.
CONTACT=''
SMTP_RELAY=0
if [ -r "${DB_FILE}" ]; then
    CONTACT=$(setting email)
    [ -n "$(setting smtp_server)" ] && [ -n "$(setting smtp_from)" ] && SMTP_RELAY=1
    if [ -z "${MAILTO}" ] && [ "${NOTIFY}" != 0 ]; then
        if [ "${NOTIFY}" = 1 ] || [ "$(setting backup-remote-notify)" != 0 ]; then
            MAILTO="${CONTACT}"
        fi
    fi
    [ "${NOTIFY}" = 1 ] && [ -z "${MAILTO}" ] \
        && echo "[$(date '+%Y-%m-%d %H:%M:%S')] note: --notify given but no contact email is set — failures will not be emailed"
fi

FAILED=()
notify() {   # $1 = subject tail, $2 = body
    [ -n "${MAILTO}" ] || return 0
    # Mail to the contact address goes out through the panel's sending method
    # when one is set, like forwarded root mail — a VPS delivering straight to
    # the MX is exactly the mail that lands in spam. forward_root_mail.php always
    # sends to the contact email, so a different --mail address stays on sendmail.
    # The [host] prefix is the full hostname because the relay adds one itself
    # unless the subject already starts with it.
    local msg
    msg=$(printf 'To: %s\nSubject: [%s] Reqad remote backup: %s\n\n%s\n' \
        "${MAILTO}" "$(hostname)" "$1" "$2")
    if [ "${SMTP_RELAY}" -eq 1 ] && [ "${MAILTO}" = "${CONTACT}" ]; then
        printf '%s\n' "${msg}" | "${REQAD}/scripts/forward_root_mail.php" >/dev/null 2>&1
    else
        printf '%s\n' "${msg}" | /usr/sbin/sendmail -t 2>/dev/null
    fi
}

# ─── ssh plumbing ───────────────────────────────────────────────────────────
SSH_OPTS=( -p "${SSH_PORT}" -o BatchMode=yes -o StrictHostKeyChecking=accept-new
           -o ServerAliveInterval=30 -o ServerAliveCountMax=6 -o Compression=no )
[ -n "${SSH_KEY}" ] && SSH_OPTS+=( -i "${SSH_KEY}" )

rsh() {   # run a command on the backup server
    ssh "${SSH_OPTS[@]}" "${SSH_USER}@${SSH_HOST}" "$@"
}

# Stream stdin into a file on the backup server. Everything large goes through
# here, so this is the one place that decides how a remote file gets written.
rput() {   # $1 = remote path (relative to the ssh user's home unless absolute)
    rsh "cat > '$1'"
}

# tar|gzip|ssh in one place so every transfer reports the failure of ANY stage
# of the pipe — without this a tar that dies half way still leaves a valid-
# looking .tar.gz on the backup server, because ssh itself exited 0.
# tar exits 1 when a file changed or vanished underneath it. On a live server
# that happens constantly (dovecot writing into a maildir, a session file being
# rotated) and the archive is still good, so stage 1 is allowed to warn when the
# caller passes tar-warn-ok. Exit 2 is a real tar error and always fails.
pipe_status_ok() {   # $1 = label  $2 = 1 if a tar warning is acceptable  $3.. = PIPESTATUS
    local label="$1" tar_warn_ok="$2"; shift 2
    local first="$1" st rc=0
    shift
    if [ "${first}" -eq 1 ] && [ "${tar_warn_ok}" -eq 1 ]; then
        log "note: ${label} — tar reported changed/vanished files (normal on a live server)"
    elif [ "${first}" -ne 0 ]; then
        log "FAILED: ${label} (exit ${first} from the producer)"
        rc=1
    fi
    for st in "$@"; do
        [ "${st}" -eq 0 ] && continue
        log "FAILED: ${label} (exit ${st} in the pipeline)"
        rc=1
    done
    return ${rc}
}

# ─── preflight ──────────────────────────────────────────────────────────────
[ "$(id -u)" -eq 0 ] || die "must run as root (it reads /etc/shadow, cron spools and every homedir)"
[ -n "${SSH_HOST}" ] || die "no backup server configured — set \$backup_server in defines.php or pass --host"
[ -n "${SSH_USER}" ] || die "no backup user configured — set \$backup_user in defines.php or pass --ssh-user"
[ -x "${REQAD}/scripts/backup.sh" ] || die "${REQAD}/scripts/backup.sh not found"
# An older backup.sh IGNORES unknown options: it would quietly build a full local
# tarball in ~/backup, exit 0, and leave no staged tree — after which the stream
# below carries the homedir alone and the archive on the backup server has no
# meta/, no config, no databases. Refuse instead.
grep -q -- '--stage-only' "${REQAD}/scripts/backup.sh" \
    || die "${REQAD}/scripts/backup.sh does not support --stage-only — update it (and restore.sh/backup_server.sh) on this server before backing up remotely"
# Same trap for the exclusions: an older backup.sh ignores --scope, writes no
# .tar-excludes, and every account would go out with everything in it again —
# including sshfs/NFS mounts inside the home directories.
grep -q -- '.tar-excludes' "${REQAD}/scripts/backup.sh" && [ -x "${REQAD}/scripts/backup_excludes.sh" ] \
    || die "${REQAD}/scripts/backup.sh does not support backup exclusions (or scripts/backup_excludes.sh is missing) — update both on this server"

# The helper scripts hardcode the sqlite3 they call. A HALF-deployed update (new
# backup.sh, stale backup_server.sh) then dies mid-run on a server that has no
# /usr/local/bin/sqlite3 — that binary is hand-built and owned by no package, so
# most servers do not have it. Check every path they name before starting.
for helper in backup.sh backup_server.sh restore.sh; do
    [ -f "${REQAD}/scripts/${helper}" ] || continue
    for sq in $(grep -oh '/[a-z/]*bin/sqlite3' "${REQAD}/scripts/${helper}" | sort -u); do
        [ -x "${sq}" ] || die "${helper} calls ${sq}, which does not exist here — that copy is stale, deploy the current one (it should use /usr/bin/sqlite3)"
    done
done

# one run at a time: a nightly that overruns must not be joined by the next one.
# A --user run (`reqad backup create <account>`) notes itself in ${LOCK}.user:
# a nightly that finds one of those holding the lock waits for it instead of
# giving up the whole night's backup for one account made by hand.
exec 9>"${LOCK}"
if ! flock -n 9; then
    if [ ${#ONLY_USERS[@]} -eq 0 ] && [ -s "${LOCK}.user" ]; then
        log "waiting for the backup of $(head -c 200 "${LOCK}.user") to finish"
        flock -w 21600 9 || die "a one-account backup still holds ${LOCK} after 6 hours"
    else
        die "another backup_remote.sh run holds ${LOCK}"
    fi
fi
if [ ${#ONLY_USERS[@]} -gt 0 ]; then
    echo "${ONLY_USERS[*]} (pid $$)" > "${LOCK}.user"
    trap 'rm -f "${LOCK}.user"' EXIT
else
    rm -f "${LOCK}.user"
fi

LOAD=$(awk -F. '{print $1}' /proc/loadavg)
if [ "${LOAD}" -ge "${MAX_LOAD}" ]; then
    die "load too high (${LOAD} >= ${MAX_LOAD})"
fi

if [ "${DRY}" -eq 1 ]; then
    log "DRY RUN — no data will be transferred"
fi

log "backup server : ${SSH_USER}@${SSH_HOST}:${SSH_PORT}${SSH_KEY:+ (key ${SSH_KEY})}"
log "remote dir    : ${REMOTE_DIR}"
log "compressor    : ${GZIP%% *}"

# csf: the outbound port has to be open or the ssh never leaves this box. That
# failure looks exactly like a backup server that is down — the connection just
# hangs and times out — so open the port (a custom ssh port is usually missing
# from TCP_OUT) instead of letting ssh guess. A dry run only reports it.
CSF_OPEN="${REQAD}/scripts/csf_open_tcp_out.sh"
if [ -f /etc/csf/csf.conf ]; then
    if [ "${DRY}" -eq 1 ]; then
        log "csf           : (dry run) would make sure outbound port ${SSH_PORT} is open"
    elif [ -x "${CSF_OPEN}" ]; then
        CSF_ST=$("${CSF_OPEN}" "${SSH_PORT}" 2>&1)
        case "${CSF_ST}" in
            updated)   log "csf           : opened outbound port ${SSH_PORT} (TCP_OUT) and reloaded csf" ;;
            unchanged|nocsf) ;;
            *)         die "csf blocks outbound port ${SSH_PORT} and opening it failed: ${CSF_ST//$'\n'/ } — add it to TCP_OUT in /etc/csf/csf.conf and run 'csf -r'" ;;
        esac
    fi
fi

rsh true || die "cannot ssh to ${SSH_USER}@${SSH_HOST}:${SSH_PORT}"

# free space: default to "at least as much as /home is using". Compression means
# that is generous, which is the point — a backup that fills the backup server
# half way through is worse than one that refuses to start.
if [ -z "${MIN_FREE_KB}" ]; then
    MIN_FREE_KB=$(df -Pk /home | awk 'NR==2 {print $3}')
fi
FREE_KB=$(rsh "df -Pk ." | awk 'NR==2 {print $4}')
if [ -n "${FREE_KB}" ] && [ "${FREE_KB}" -lt "${MIN_FREE_KB}" ]; then
    die "not enough free space on ${SSH_HOST}: ${FREE_KB} KB free, ${MIN_FREE_KB} KB required"
fi
log "free on backup server: ${FREE_KB} KB (required ${MIN_FREE_KB} KB)"

# ─── account list ───────────────────────────────────────────────────────────
if [ ${#ONLY_USERS[@]} -gt 0 ]; then
    USERS=( "${ONLY_USERS[@]}" )
else
    # the panel's accounts table is the inventory; a row whose system user is
    # gone (half-deleted account) is skipped rather than failing the run
    mapfile -t USERS < <(${SQLITE} "${DB_FILE}" "SELECT user FROM accounts ORDER BY user")
fi
[ ${#USERS[@]} -gt 0 ] || die "no accounts to back up"
log "accounts      : ${#USERS[@]}"

if [ "${DRY}" -eq 0 ]; then
    rsh "mkdir -p '${REMOTE_DIR}/accounts' '${REMOTE_DIR}/databases' '${REMOTE_DIR}/system'" \
        || die "cannot create ${REMOTE_DIR} on ${SSH_HOST}"
fi

# wait for the box to calm down between accounts — a nightly backup must not be
# the reason a customer's site times out
cool_down() {
    local l
    l=$(awk -F. '{print $1}' /proc/loadavg)
    while [ "${l}" -ge "${COOL_LOAD}" ]; do
        log "waiting for load to drop (${l} >= ${COOL_LOAD})"
        sleep 30
        l=$(awk -F. '{print $1}' /proc/loadavg)
    done
}

# ─── system bundles ─────────────────────────────────────────────────────────
if [ "${DO_SYSTEM}" -eq 1 ]; then
    log "── system files ──"
    # the installed package list, so a rebuild starts from the same set
    rpm -qa | sort > /root/rpmlist.txt

    # only the paths that exist on this box (pdns vs named, apache vs nginx, …)
    SYS_PATHS=()
    # /etc carries exim, dovecot, nginx, httpd, letsencrypt, reqad, php-fpm.d AND
    # /etc/opt/remi/php*/ (the per-version php.ini + pools). root/.my.cnf is named
    # explicitly because backup.sh and restore.sh both run mysql through it — the
    # rest of /root is 1.7 GB of scratch and is deliberately not backed up.
    for p in etc var/spool/cron var/lib/rpm root/.ssh root/.my.cnf root/rpmlist.txt var/lib/pdns etc/pdns var/lib/reqad; do
        [ -e "/${p}" ] && SYS_PATHS+=( "${p}" )
    done

    # Also pushed as two standalone files, because restore_server.sh has to read
    # them BEFORE it decides whether unpacking /etc onto a rebuilt box is safe.
    # They are inside the bundle as well, but root/rpmlist.txt sits behind
    # var/lib/rpm in it, so digging them out means streaming a few hundred MB.
    if [ "${DRY}" -eq 0 ]; then
        rput "${REMOTE_DIR}/system/rpmlist.txt" < /root/rpmlist.txt \
            || log "note: could not write system/rpmlist.txt"
        [ -f /etc/os-release ] && { rput "${REMOTE_DIR}/system/os-release" < /etc/os-release \
            || log "note: could not write system/os-release"; }
    fi

    if [ "${DRY}" -eq 1 ]; then
        log "would stream: tar ${SYS_PATHS[*]} → ${REMOTE_DIR}/system/system_files.tar.gz"
    else
        tar cf - --warning=no-file-changed --warning=no-file-removed \
            -C / "${SYS_PATHS[@]}" \
            | ${GZIP} | rput "${REMOTE_DIR}/system/system_files.tar.gz"
        pipe_status_ok "system_files.tar.gz" 1 "${PIPESTATUS[@]}" || FAILED+=("system_files")
    fi

    # panel state (db, sieve tree, defines.php, ini) — backup_server.sh already
    # knows exactly what belongs in there, so let it build the tarball and only
    # push the result. It is small; there is nothing to stream.
    log "── panel state ──"
    if [ "${DRY}" -eq 1 ]; then
        log "would run backup_server.sh and push it to ${REMOTE_DIR}/system/reqad-server.tar.gz"
    else
        SRV_LOG=$(mktemp /var/tmp/reqad-srvbackup.XXXXXX)
        "${REQAD}/scripts/backup_server.sh" > "${SRV_LOG}" 2>&1
        SRV_OUT=$(sed -n 's/^Created //p' "${SRV_LOG}")
        if [ -n "${SRV_OUT}" ] && [ -f "${SRV_OUT}" ]; then
            rput "${REMOTE_DIR}/system/reqad-server.tar.gz" < "${SRV_OUT}" \
                && rm -f "${SRV_OUT}" \
                || FAILED+=("reqad-server")
        else
            log "FAILED: backup_server.sh produced no archive"
            [ -s "${SRV_LOG}" ] && tail -10 "${SRV_LOG}" | sed 's/^/    /'
            FAILED+=("reqad-server")
        fi
        rm -f "${SRV_LOG}"
    fi
fi

# ─── accounts ───────────────────────────────────────────────────────────────
for U in "${USERS[@]}"; do
    [ -n "${U}" ] || continue
    if ! id -u "${U}" >/dev/null 2>&1; then
        log "skip ${U}: no such system user"
        continue
    fi
    cool_down
    log "── account ${U} ──"

    if [ "${DRY}" -eq 1 ]; then
        log "would stage ${U} and stream → ${REMOTE_DIR}/accounts/${U}.tar.gz"
        # the same call backup.sh makes, so a dry run shows exactly what tonight's
        # archive would leave out (mounts, rules, .nobackup markers)
        XD=$(mktemp -d "${STAGE_BASE}.dry.XXXXXX" 2>/dev/null) || { mkdir -p "$(dirname "${STAGE_BASE}")"; XD=$(mktemp -d "${STAGE_BASE}.dry.XXXXXX"); }
        "${REQAD}/scripts/backup_excludes.sh" build "${U}" nightly "${XD}" "${XD}/excludes.txt"
        if [ -s "${XD}/excludes.txt" ]; then
            grep -v '^#' "${XD}/excludes.txt" | while IFS=$'\t' read -r k w d; do log "  would exclude ${k}: ${w}  (${d})"; done
        else
            log "  nothing excluded"
        fi
        for xdb in $("${REQAD}/scripts/backup_excludes.sh" dbs "${U}" nightly); do log "  would exclude db: ${xdb}  (restored empty)"; done
        rm -rf "${XD}"
        continue
    fi

    STAGE=$(mktemp -d "${STAGE_BASE}.XXXXXX" 2>/dev/null) || { mkdir -p "$(dirname "${STAGE_BASE}")"; STAGE=$(mktemp -d "${STAGE_BASE}.XXXXXX"); }

    # everything except the homedir: config, ssl, cron, meta, dns, email and the
    # database dumps under the threshold
    DBFLAG=()
    [ "${DO_DB}" -eq 1 ] && DBFLAG=( -d --db-max-mb "${DB_MAX_MB}" )
    STAGE_LOG="${STAGE}/.stage.log"
    "${REQAD}/scripts/backup.sh" "${U}" -w -m "${DBFLAG[@]}" --scope nightly --stage-only "${STAGE}" > "${STAGE_LOG}" 2>&1
    STAGE_RC=$?
    # exit 0 is not enough: backup.sh exits 0 on "user does not exist" too, and an
    # empty tree means the archive would be a homedir with no account metadata —
    # which restore.sh cannot rebuild an account from. Never stream that.
    if [ ${STAGE_RC} -ne 0 ] || [ ! -d "${STAGE}/backup-${U}" ]; then
        log "FAILED: staging ${U} (exit ${STAGE_RC}, backup-${U} $([ -d "${STAGE}/backup-${U}" ] && echo present || echo missing))"
        [ -s "${STAGE_LOG}" ] && tail -20 "${STAGE_LOG}" | sed 's/^/    /'
        FAILED+=("${U}:stage")
        rm -rf "${STAGE}"
        continue
    fi
    rm -f "${STAGE_LOG}"

    # What backup.sh decided to leave out of the homedir (Exclusions tab rules,
    # filesystems mounted inside it, .nobackup markers). The patterns are all
    # "<user>/..." and --anchored, so they cannot touch the staged tree, and the
    # flags file is whitelisted rather than trusted.
    mapfile -t XFLAGS < <(grep -xE -- '--exclude-tag=\.nobackup|--exclude-caches' "${STAGE}/.tar-flags" 2>/dev/null)
    XREC="${STAGE}/backup-${U}/excludes.txt"
    if [ -s "${XREC}" ]; then
        grep -v '^#' "${XREC}" | while IFS=$'\t' read -r k w d; do log "  excluded ${k}: ${w}  (${d})"; done
    fi

    # staged tree + /home/<user> in ONE tar, straight into the ssh pipe. The
    # transform rewrites /home/<user> to backup-<user>/homedir/ exactly the way
    # backup.sh does, so restore.sh sees the archive it expects; S/H keep symlink
    # and hardlink targets untouched.
    #
    # ORDER IS LOAD-BEARING: the staged tree goes in FIRST, the homedir second.
    # That puts backup-<user>/databases/*.sql at the very front of the archive, so
    # restore_remote.sh --mode database can pull one dump out with
    # `tar --occurrence=1` after reading a few hundred MB instead of all 48 GB.
    # Swap these two sources and that restore silently becomes a full-archive read.
    tar cf - --warning=no-file-changed --warning=no-file-removed \
        --anchored --exclude-from="${STAGE}/.tar-excludes" "${XFLAGS[@]}" \
        -C "${STAGE}" "backup-${U}" \
        --transform "s,^${U}/,backup-${U}/homedir/,SH" \
        --transform "s,^${U}\$,backup-${U}/homedir,SH" \
        -C /home "${U}" \
        | ${GZIP} | rput "${REMOTE_DIR}/accounts/${U}.tar.gz"
    if pipe_status_ok "${U}.tar.gz" 1 "${PIPESTATUS[@]}"; then
        log "streamed ${U}.tar.gz"
    else
        FAILED+=("${U}:archive")
    fi

    # databases too big to spool locally — dumped straight into their own pipe
    BIGLIST="${STAGE}/backup-${U}/databases/_streamed_separately.txt"
    if [ "${DO_DB}" -eq 1 ] && [ -s "${BIGLIST}" ]; then
        rsh "mkdir -p '${REMOTE_DIR}/databases/${U}'" || FAILED+=("${U}:dbdir")
        while read -r DB; do
            [ -n "${DB}" ] || continue
            log "streaming database ${DB}"
            ${MYSQLDUMP} --opt --lock-tables=false --single-transaction "${DB}" 2>/dev/null \
                | ${GZIP} | rput "${REMOTE_DIR}/databases/${U}/${DB}.sql.gz"
            pipe_status_ok "${DB}.sql.gz" 0 "${PIPESTATUS[@]}" || FAILED+=("${U}:${DB}")
        done < "${BIGLIST}"
    fi

    # ── per-account index ─────────────────────────────────────────────────
    # ~1 KB of plain text beside the archive, listing what is IN that archive.
    # Without it the panel cannot answer "what can I restore for this account?"
    # without streaming a multi-GB archive back just to run `tar tz`. Written only
    # after a successful stream (an index must never advertise a truncated
    # archive) and before the staging tree is removed, since it reads databases/.
    if [[ " ${FAILED[*]:-} " != *" ${U}:archive "* ]]; then
        ARCH_BYTES=$(rsh "stat -c %s '${REMOTE_DIR}/accounts/${U}.tar.gz'" 2>/dev/null)
        {
            echo "user ${U}"
            echo "date ${DATE}"
            echo "domain $(${SQLITE} "${DB_FILE}" "SELECT domain FROM accounts WHERE user='${U}'" 2>/dev/null)"
            echo "archive_bytes ${ARCH_BYTES:-0}"
            # one du of the whole homedir — enough for the restore space check.
            # A du per top-level entry would re-walk the biggest homedirs a second
            # time every night, which is not worth a prettier listing.
            echo "home_kb $(du -skx "/home/${U}" 2>/dev/null | cut -f1)"
            # top-level homedir entries: what a partial restore can be offered for.
            # A mount point was left out of the archive, so it is not offered —
            # and it is skipped BEFORE the -e test, which would stat a possibly
            # dead sshfs.
            declare -A XMOUNT=()
            [ -s "${XREC}" ] && while IFS=$'\t' read -r k w d; do
                [ "${k}" = mount ] && XMOUNT["${w}"]=1
            done < <(grep -v '^#' "${XREC}")
            for e in "/home/${U}"/*; do
                n=$(basename "${e}")
                [ -n "${XMOUNT[${n}]:-}" ] && continue
                [ -e "${e}" ] || continue
                if   [ -L "${e}" ]; then t=link
                elif [ -d "${e}" ]; then t=dir
                else                     t=file
                fi
                echo "home ${n} ${t}"
            done
            # what was left out: "excl <kind> <path>" (path last, it may hold spaces)
            [ -s "${XREC}" ] && grep -v '^#' "${XREC}" | awk -F'\t' '{print "excl " $1 " " $2}'
            # databases, and WHICH of the two places each dump ended up in
            if [ -d "${STAGE}/backup-${U}/databases" ]; then
                for f in "${STAGE}/backup-${U}/databases"/*.sql; do
                    [ -e "${f}" ] || continue
                    b=$(basename "${f}" .sql)
                    case "${b}" in _*) continue;; esac
                    echo "db ${b} $(( ($(stat -c %s "${f}") + 1023) / 1024 )) archive"
                done
                if [ -s "${BIGLIST}" ]; then
                    while read -r bigdb; do
                        [ -n "${bigdb}" ] || continue
                        bz=$(rsh "stat -c %s '${REMOTE_DIR}/databases/${U}/${bigdb}.sql.gz'" 2>/dev/null)
                        echo "db ${bigdb} $(( ${bz:-0} / 1024 )) remote"
                    done < "${BIGLIST}"
                fi
            fi
        } | rput "${REMOTE_DIR}/accounts/${U}.index" || log "note: could not write the index for ${U}"
    fi

    # the staging tree holds shadow/grants/dovecot hashes — do not leave it behind
    rm -rf "${STAGE}"
done

# ─── manifest + rotation ────────────────────────────────────────────────────
# A --user run is a partial one (a test, or one account redone). Writing its
# MANIFEST over tonight's would make that dated directory claim to hold only
# those accounts, so an existing MANIFEST is left alone.
KEEP_MANIFEST=0
if [ "${DRY}" -eq 0 ] && [ ${#ONLY_USERS[@]} -gt 0 ] && rsh "test -s '${REMOTE_DIR}/MANIFEST.txt'"; then
    KEEP_MANIFEST=1
    log "partial run (--user): kept the existing ${REMOTE_DIR}/MANIFEST.txt"
    # but its failures go on the "failed" line: this run overwrote those
    # accounts' archives, and a MANIFEST still saying "none" would offer a
    # half-written archive as a good one (backup_remote_list() reads that line)
    if [ ${#FAILED[@]} -gt 0 ]; then
        rsh "sed -i -E 's/^(failed *: *)(none)?(.*)\$/\\1\\3 ${FAILED[*]}/' '${REMOTE_DIR}/MANIFEST.txt'" \
            || log "note: could not add the failures to ${REMOTE_DIR}/MANIFEST.txt"
    fi
fi
if [ "${DRY}" -eq 0 ] && [ "${KEEP_MANIFEST}" -eq 0 ]; then
    {
        echo "Reqad full remote backup"
        echo "host    : $(hostname -f 2>/dev/null || hostname)"
        echo "date    : $(date -Is)"
        echo "accounts: ${#USERS[@]}"
        echo "db-max  : ${DB_MAX_MB} MB (larger databases are under databases/<user>/)"
        echo "failed  : ${FAILED[*]:-none}"
        echo
        echo "restore an account:  reqad/scripts/restore.sh accounts/<user>.tar.gz"
        echo "restore panel state: reqad/scripts/backup_server.sh --restore system/reqad-server.tar.gz"
    } | rput "${REMOTE_DIR}/MANIFEST.txt"

    # Rotation runs only on a clean run: pruning old backups right after a run
    # that half failed is how you end up with nothing to restore from.
    if [ "${KEEP}" -gt 0 ] && [ ${#FAILED[@]} -eq 0 ]; then
        if [ "${KEEP}" -gt ${#KEEP_LADDER[@]} ]; then
            log "rotation: --keep ${KEEP} is more than the ${#KEEP_LADDER[@]} the ladder has, using ${#KEEP_LADDER[@]}"
            KEEP=${#KEEP_LADDER[@]}
        fi
        # one ssh for the whole inventory: "<date> ok|bad" per dated directory
        INVENTORY=$(rsh "cd '${DEST:-.}' 2>/dev/null || exit 0
            for d in 20[0-9][0-9]-[0-9][0-9]-[0-9][0-9]; do
                [ -d \"\$d\" ] || continue
                if grep -qE '^failed *: *none\$' \"\$d/MANIFEST.txt\" 2>/dev/null
                then echo \"\$d ok\"; else echo \"\$d bad\"; fi
            done")
        KEEP_SET=$(echo "${INVENTORY}" | rotation_keep "${KEEP}" "${DATE}")
        OLD=$(echo "${INVENTORY}" | awk '{print $1}' | grep -vxF -f <(echo "${KEEP_SET}") | grep -E '^20[0-9]{2}-')
        # tonight's backup is always the newest one, so a keep list without it
        # means the inventory is not what we think it is — delete nothing
        if ! echo "${KEEP_SET}" | grep -qxF "${DATE}"; then
            log "rotation skipped — ${DATE} not found in the backup listing"
        elif [ -n "${OLD}" ]; then
            log "rotating: keeping $(echo ${KEEP_SET}), removing $(echo ${OLD})"
            echo "${OLD}" | while read -r d; do
                [ -n "${d}" ] && rsh "rm -rf '${DEST:-.}/${d}'"
            done
        fi
    elif [ "${KEEP}" -gt 0 ]; then
        log "rotation skipped — the run had failures, old backups are kept"
    fi
fi

if [ ${#FAILED[@]} -gt 0 ]; then
    log "DONE with ${#FAILED[@]} failure(s): ${FAILED[*]}"
    notify "${#FAILED[@]} failure(s)" "Remote backup to ${SSH_HOST}:${REMOTE_DIR} finished with failures:

${FAILED[*]}

See ${REQAD}/log/backup_remote.log on ${HOST_SHORT}."
    exit 1
fi

log "DONE — ${#USERS[@]} account(s) → ${SSH_USER}@${SSH_HOST}:${REMOTE_DIR}"
exit 0
