#!/bin/bash
# Upgrade MariaDB to a newer major version (10.6 -> 10.11 LTS), with a way back.
#
# MariaDB 10.6 stopped getting security fixes on 6 July 2026; 10.11 LTS gets
# them until 16 February 2028. MariaDB's own RPMs refuse to replace a server of
# another major version (their %pre script stops the transaction), so the
# upgrade follows MariaDB's procedure: point the repository at the new version,
# stop the server, remove MariaDB-server, install the new one, start it and run
# mariadb-upgrade. Since 10.8 changed InnoDB's redo log format, a server that
# has run 10.11 cannot go back to 10.6 on the same files - so before anything
# changes, the stopped data folder is copied (/var/lib/mysql.pre-10.11), and
# --rollback puts the old packages, configuration and that copy back.
#
# What it does, in order:
#   checks (all read-only; --check stops after them):
#     the MariaDB.org package of a version this script upgrades from, running;
#     no Galera / replica; the repository file can be pointed at the new version
#     and offers it; disk space for the copy; options the new version no longer
#     knows (it would not start); InnoDB page compression with an algorithm
#     other than zlib (those tables could not be read); Magento shops (Magento
#     releases check the database version and refuse 10.11 unless patched);
#     optionally CHECK TABLE everything (--check-tables, slow, locks tables).
#   then, after "yes" (or --yes), in a transient unit reqad-mariadb-upgrade
#   (so a dropped ssh session cannot stop it halfway; the terminal only follows
#   its log):
#     setup_mariadb_config.sh (LimitNOFILE drop-in, explicit_defaults_for_
#     timestamp = 0); configuration, repository file and package list saved to
#     /root/reqad-mariadb-upgrade-<time>/; repository switched and the new
#     packages downloaded BEFORE the server stops (no download, no change);
#     innodb_fast_shutdown=0 + stop; data folder copied; MariaDB-server removed
#     (rpm -e --nodeps: nothing else goes) and the new one installed, the other
#     MariaDB-* packages and galera upgraded; option files changed here put
#     back (the package's new one beside them as <file>.rpmnew-<version>, which
#     MariaDB does not read; [mariadb-10.6] groups renamed), untouched package
#     files take the new version; the new mariadbd checks the option files; start;
#     mariadb-upgrade; a test table; programs still using the old client library
#     restarted; server-software.ini mariaddb= updated. monit, when it runs,
#     is stopped while MariaDB is down (its "check process mysql" would start
#     the server mid-copy or with the package's option files) and started
#     again at the end; a server something else started anyway is stopped.
#   A failure before the new server has started undoes everything at once
#   (old packages, repository, configuration - the data was never touched).
#   A failure to start the new server rolls back automatically too.
#
# Usage:
#   upgrade_mariadb.sh --check [--to=10.11] [--check-tables] [--copy-dir=DIR]
#   upgrade_mariadb.sh [--to=10.11] [--yes] [--copy-dir=DIR] [--allow-magento]
#                      [--check-tables]
#   upgrade_mariadb.sh --rollback [--yes]   back to the version before the last upgrade
#   upgrade_mariadb.sh --remove-copy [--yes] delete the data copy once the new
#                                            version has run fine for a while
#   upgrade_mariadb.sh --status              what the last run did
#
# --copy-dir=DIR  where the data copy goes (default: next to the data folder,
#                 <datadir>.pre-<version>); must not exist yet.
# Sites get database errors while the server is stopped: from the stop to the
# start, mostly the copy (about 1-2 minutes per 10 GB on SSD) and the slow
# shutdown.

VERSION_SCRIPT='1.1 - Dec 19, 2026'

FROM_OK='10.6'          # majors this script upgrades from
TO_OK='10.11'           # majors it upgrades to
TO=10.11

# options each target version no longer knows (mariadbd would not start)
removed_options() {
    case "$1" in
        10.11) echo "innodb_log_write_ahead_size innodb_version wsrep_replicate_myisam wsrep_strict_ddl" ;;
    esac
}

RQ=/usr/local/reqad
INI=$RQ/etc/server-software.ini
UNIT=reqad-mariadb-upgrade
LOCK=/run/reqad-mariadb-upgrade.lock

case " $* " in *" --help "*|*" -h "*) sed -n '2,/^VERSION_SCRIPT/p' "$0" | sed '$d; s/^# \{0,1\}//'; exit 0 ;; esac
if [ "$(id -u)" -ne 0 ]; then
    echo "This script must be run as root" >&2
    exit 1
fi
export HOME=/root     # mariadb clients read /root/.my.cnf (a transient unit has no HOME)

MODE=upgrade; YES=0; ALLOW_MAGENTO=0; CHECK_TABLES=0; COPY_DIR=; WORK=
for a in "$@"; do
    case "$a" in
        --check)          MODE=check ;;
        --rollback)       MODE=rollback ;;
        --remove-copy)    MODE=removecopy ;;
        --status)         MODE=status ;;
        --yes)            YES=1 ;;
        --allow-magento)  ALLOW_MAGENTO=1 ;;
        --check-tables)   CHECK_TABLES=1 ;;
        --to=*)           TO=${a#--to=} ;;
        --copy-dir=*)     COPY_DIR=${a#--copy-dir=} ;;
        --run-upgrade=*)  MODE=run-upgrade; WORK=${a#--run-upgrade=} ;;
        --run-rollback=*) MODE=run-rollback; WORK=${a#--run-rollback=} ;;
        -h|--help)        sed -n '2,/^VERSION_SCRIPT/p' "$0" | sed '$d; s/^# \{0,1\}//'; exit 0 ;;
        *) echo "Unknown option: $a (see --help)" >&2; exit 2 ;;
    esac
done

if ! echo " $TO_OK " | grep -q " $TO "; then
    echo "This script upgrades to: $TO_OK (asked: $TO)" >&2
    exit 2
fi

G='\033[0;32m'; R='\033[0;31m'; Y='\033[0;33m'; N='\033[0m'
[ -t 1 ] || { G=; R=; Y=; N=; }
ok()   { echo -e "  [${G} OK ${N}] $*"; }
warn() { echo -e "  [${Y}WARN${N}] $*"; WARNS=$((WARNS+1)); }
bad()  { echo -e "  [${R}FAIL${N}] $*"; FAILS=$((FAILS+1)); }
log()  { echo "$(date '+%F %T') $*"; }
die()  { log "ERROR: $*"; exit 1; }

sql()  { mariadb -NB -e "$1" 2>&1; }

major_of() { echo "$1" | sed -nE 's/^([0-9]+\.[0-9]+)\..*/\1/p'; }
srv_ver()  { rpm -q --qf '%{VERSION}' MariaDB-server 2>/dev/null | grep -E '^[0-9]'; }

# the yum repo file and section that hold the MariaDB server repository
find_repo() {
    REPO_FILE=; REPO_ID=; REPO_URL=
    local f
    for f in /etc/yum.repos.d/*.repo; do
        [ -f "$f" ] || continue
        local hit
        hit=$(awk '
            /^\[.*\]/ { id=$0; gsub(/[\[\] \t]/, "", id) }
            /^[ \t]*baseurl[ \t]*=/ {
                u=$0; sub(/^[ \t]*baseurl[ \t]*=[ \t]*/, "", u)
                if (u ~ /mariadb-server\/[0-9]+\.[0-9]+\// || u ~ /yum\.mariadb\.org\/[0-9]+\.[0-9]+\// || u ~ /\/mariadb-[0-9]+\.[0-9]+\//) { print id " " u; exit }
            }' "$f")
        if [ -n "$hit" ]; then
            REPO_FILE=$f; REPO_ID=${hit%% *}; REPO_URL=${hit#* }
            return 0
        fi
    done
    return 1
}

# a MariaDB repository URL pointed at another major version
url_for() {   # url from to
    local fe=${2//./\\.}
    echo "$1" | sed -E "s#(mariadb-server/|yum\.mariadb\.org/|/mariadb-)${fe}/#\1$3/#"
}

switch_repo() {   # from to
    local fe=${1//./\\.}
    sed -i -E "/^[ \t]*baseurl[ \t]*=/ s#(mariadb-server/|yum\.mariadb\.org/|/mariadb-)${fe}/#\1$2/#" "$REPO_FILE"
    dnf -q clean expire-cache >/dev/null 2>&1
}

wait_stopped() {
    local i
    for i in $(seq 1 3600); do
        pgrep -x 'mariadbd|mysqld' >/dev/null 2>&1 || return 0
        [ $((i % 30)) = 0 ] && log "  still shutting down ($i s)..."
        sleep 1
    done
    return 1
}

# processes still mapping a client library that the package change replaced
restart_lib_users() {
    local units= pid u
    for pid in $(grep -lE 'lib(mariadb|mysqlclient)[^ ]*\.so.* \(deleted\)' /proc/[0-9]*/maps 2>/dev/null | cut -d/ -f3 | sort -un); do
        u=$(ps -o unit= -p "$pid" 2>/dev/null | awk '{print $1}')
        case "$u" in ""|*.scope|"$UNIT"*|init.scope|-) ;; *) units="$units $u" ;; esac
    done
    units=$(echo "$units" | tr ' ' '\n' | grep -v '^$' | sort -u | tr '\n' ' ')
    if [ -n "$units" ]; then
        log "Restarting services still using the old client library: $units"
        for u in $units; do systemctl try-restart "$u" || log "  could not restart $u"; done
    fi
}

ini_set() {   # the key is mariaddb= on most servers, mariadb= on some older ones
    [ -f "$INI" ] && grep -qE '^mariadd?b=' "$INI" && sed -i -E "s/^(mariadd?b)=.*/\1=$1/" "$INI"
}

# Watchdogs that start a stopped MariaDB on their own (monit's "check process
# mysql") must not run while it is stopped on purpose: a start during the copy
# makes the copy useless, a start right after the package change runs the new
# server with the package's option files. monit is stopped and started again
# when the run ends (trap in the runners), whatever the outcome.
hold_watchdogs() {
    if systemctl is-active -q monit 2>/dev/null; then
        systemctl stop monit && state_set monit_held 1 && log "monit stopped until the end of this run (it would start MariaDB)"
    fi
}
release_watchdogs() {
    [ "$(state_get monit_held)" = 1 ] || return 0
    systemctl start monit && log "monit started again"
    state_set monit_held 0
}

# a MariaDB someone else started while this run had it stopped: a running
# process, or (once STARTS_SEEN is set, after our own stop) a new "Starting"
# line of mariadb.service in the journal - that also catches a start still in
# its ExecStartPre, or one the package scripts stopped again since
STARTS_SEEN=
starts_since_stop() {
    journalctl -q -u mariadb.service --since "@$(state_get stopped_at)" -o cat 2>/dev/null | grep -c '^Starting '
}
started_behind_us() {
    pgrep -x 'mariadbd|mysqld' >/dev/null 2>&1 && return 0
    [ -n "$STARTS_SEEN" ] && [ "$(starts_since_stop)" -gt "$STARTS_SEEN" ]
}
stop_intruder() {   # what was going on
    local pid
    pid=$(pgrep -x 'mariadbd|mysqld' | head -1)
    if [ -n "$pid" ]; then
        log "WARNING: MariaDB was started by something else $1 (pid $pid, since $(ps -o lstart= -p "$pid" 2>/dev/null)) - stopping it"
    else
        log "WARNING: MariaDB was started by something else $1 (journal of mariadb.service) - stopping it"
    fi
    systemctl stop mariadb >/dev/null 2>&1
    [ -n "$pid" ] && kill "$pid" 2>/dev/null
    wait_stopped || return 1
    [ -n "$STARTS_SEEN" ] && STARTS_SEEN=$(starts_since_stop)
    return 0
}

state_set() {   # key value  (in $WORK/state)
    local f=$WORK/state
    if grep -q "^$1=" "$f" 2>/dev/null; then
        sed -i "s|^$1=.*|$1=$2|" "$f"
    else
        echo "$1=$2" >> "$f"
    fi
}
state_get() { sed -n "s|^$1=||p" "$WORK/state" 2>/dev/null | tail -1; }

latest_work() {
    ls -1d /root/reqad-mariadb-upgrade-* 2>/dev/null | sort | tail -1
}

# ----------------------------------------------------------------------------
# checks
# ----------------------------------------------------------------------------
prechecks() {
    FAILS=0; WARNS=0
    echo "Checks for MariaDB -> $TO"

    if rpm -q mariadb-server >/dev/null 2>&1; then
        bad "The distribution's mariadb-server package is installed, not MariaDB.org's MariaDB-server: this script handles only the latter"
        return
    fi
    CUR=$(srv_ver)
    if [ -z "$CUR" ]; then bad "MariaDB-server is not installed"; return; fi
    FROM=$(major_of "$CUR")
    if [ "$FROM" = "$TO" ]; then
        ok "MariaDB-server $CUR is already $TO"
        ALREADY=1; return
    fi
    if ! echo " $FROM_OK " | grep -q " $FROM "; then
        bad "MariaDB-server $CUR: this script upgrades only from $FROM_OK"
        return
    fi
    ok "MariaDB-server $CUR installed (from MariaDB.org)"

    if ! systemctl is-active -q mariadb; then
        bad "mariadb.service is not running - start it first (the checks and the clean shutdown need it)"
        return
    fi
    local v
    v=$(sql 'SELECT VERSION()')
    if ! echo "$v" | grep -q "^$FROM"; then
        bad "Cannot query the server as root ($v)"
        return
    fi
    ok "server answers: $v"

    if [ "$(sql 'SELECT @@wsrep_on')" = "1" ]; then
        bad "Galera replication is on: upgrade a cluster node by node by hand, not with this script"
    fi
    if [ -n "$(mariadb -NB -e 'SHOW ALL SLAVES STATUS' 2>/dev/null)" ]; then
        bad "This server is a replica: upgrade it by hand (replica before primary)"
    fi

    # repository
    if ! find_repo; then
        bad "No yum repository file with a MariaDB server baseurl (/etc/yum.repos.d/*.repo)"
    else
        NEW_URL=$(url_for "$REPO_URL" "$FROM" "$TO")
        if [ "$NEW_URL" = "$REPO_URL" ]; then
            bad "Repository $REPO_FILE [$REPO_ID] baseurl does not name $FROM: $REPO_URL"
        else
            local avail
            avail=$(dnf -q --disablerepo='*' --repofrompath="reqadmdbcheck,$NEW_URL" \
                --setopt=reqadmdbcheck.gpgcheck=0 --setopt=reqadmdbcheck.module_hotfixes=1 \
                repoquery --qf '%{version}' MariaDB-server 2>/dev/null | grep -E "^$TO\." | sort -V | tail -1)
            if [ -n "$avail" ]; then
                ok "repository $REPO_FILE [$REPO_ID] can switch to $NEW_URL (MariaDB-server $avail there)"
                NEW_AVAIL=$avail
            else
                bad "MariaDB-server $TO not found at $NEW_URL (network? repository layout?)"
            fi
        fi
    fi

    # disk space for the copy
    DATADIR=$(sql 'SELECT @@datadir' | sed 's#/*$##')
    if [ -z "$DATADIR" ] || [ ! -d "$DATADIR" ]; then
        bad "Cannot find the data folder ($DATADIR)"
    else
        [ -n "$COPY_DIR" ] || COPY_DIR="$DATADIR.pre-$TO"
        COPY_DIR=${COPY_DIR%/}
        case "$COPY_DIR" in /?*) ;; *) bad "--copy-dir must be an absolute path" ;; esac
        case "$COPY_DIR/" in
            "$DATADIR"/*) bad "--copy-dir must not be inside the data folder $DATADIR" ;;
        esac
        if [ -e "$COPY_DIR" ]; then
            bad "$COPY_DIR exists already (an earlier copy? remove it or give --copy-dir=)"
        else
            local parent used free need
            parent=$(dirname "$COPY_DIR")
            if [ ! -d "$parent" ]; then
                bad "Folder $parent does not exist"
            else
                used=$(du -sk "$DATADIR" 2>/dev/null | awk '{print $1}')
                free=$(df -Pk "$parent" | awk 'NR==2 {print $4}')
                # the copy + 10% + 1 GB for the new packages and the server's own growth
                need=$(( used + used / 10 + 1048576 ))
                DATA_KB=$used
                if [ "$free" -lt "$need" ]; then
                    bad "Not enough space for the data copy in $parent: data $((used/1024)) MB, free $((free/1024)) MB, need $((need/1024)) MB - free space or use --copy-dir= on another disk"
                else
                    ok "data folder $DATADIR $((used/1024)) MB, copy to $COPY_DIR ($((free/1024)) MB free)"
                fi
            fi
        fi
    fi

    # options the new version does not know
    local opts o found=
    opts=$(my_print_defaults --mysqld 2>/dev/null | sed -nE 's/^--([^=]+).*/\1/p' | tr '-' '_' | sort -u)
    for o in $(removed_options "$TO"); do
        echo "$opts" | grep -qx "$o" && found="$found $o"
    done
    # groups only the new version reads: what is in them is checked first at the upgrade
    local newgrp
    newgrp=$(my_print_defaults "mariadb-$TO" "mysqld-$TO" 2>/dev/null | tr '\n' ' ')
    [ -n "$newgrp" ] && warn "Option files have settings for [mariadb-$TO] / [mysqld-$TO] (not used now): $newgrp- the upgrade checks them with the new server before starting it"
    if [ -n "$found" ]; then
        bad "Option files set options MariaDB $TO no longer has (it would not start):$found - remove them from /etc/my.cnf / /etc/my.cnf.d"
    else
        ok "no option MariaDB $TO removed is set"
    fi

    # page compression with another algorithm than zlib
    local alg pc
    alg=$(sql 'SELECT @@innodb_compression_algorithm')
    pc=$(sql "SELECT COUNT(*) FROM information_schema.TABLES WHERE CREATE_OPTIONS LIKE '%page_compressed%'")
    if [ "${pc:-0}" -gt 0 ] && [ "$alg" != "zlib" ] && [ "$alg" != "none" ]; then
        bad "$pc page-compressed table(s) with innodb_compression_algorithm=$alg: install the matching MariaDB-provider-$alg package with $TO first, else they cannot be read"
    else
        ok "InnoDB compression: algorithm $alg, $pc page-compressed table(s)"
    fi

    # Magento: refuses database versions it does not list
    local mag
    mag=$(sql "SELECT t.TABLE_SCHEMA FROM information_schema.TABLES t
                WHERE t.TABLE_NAME LIKE '%setup\\_module'
                  AND EXISTS (SELECT 1 FROM information_schema.TABLES c WHERE c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME LIKE '%core\\_config\\_data')
                GROUP BY t.TABLE_SCHEMA" | tr '\n' ' ')
    if [ -n "${mag// /}" ]; then
        if [ "$ALLOW_MAGENTO" = 1 ]; then
            warn "Magento databases: $mag- --allow-magento given; each shop needs a release that accepts $TO, Adobe's patch ACSD-69086 or its own di.xml override, else it stops with \"Current version of RDBMS is not supported\""
        else
            bad "Magento databases: $mag- Magento checks the database version and stops with \"Current version of RDBMS is not supported\" on releases that do not list $TO. Patch or update each shop first (Adobe's ACSD-69086 or a di.xml override), then run again with --allow-magento"
        fi
    else
        ok "no Magento database found"
    fi

    # LimitNOFILE / timestamp pin (fixed by setup_mariadb_config.sh during the upgrade)
    if [ ! -f /etc/systemd/system/mariadb.service.d/reqad.conf ]; then
        warn "no LimitNOFILE drop-in yet: the upgrade writes it (setup_mariadb_config.sh)"
    fi
    if ! my_print_defaults --mysqld 2>/dev/null | grep -qiE '^--explicit[-_]defaults[-_]for[-_]timestamp'; then
        warn "explicit_defaults_for_timestamp not pinned yet: the upgrade adds = 0 (10.11 would default to 1)"
    fi
    if systemctl is-active -q monit 2>/dev/null; then
        ok "monit runs: it is stopped while MariaDB is down and started again at the end"
    fi

    if [ "$CHECK_TABLES" = 1 ]; then
        echo "  CHECK TABLE on every table (this can take a while)..."
        local errs
        errs=$(mariadb-check --all-databases --check --silent 2>&1 | grep -vE '^\s*$' | head -20)
        if [ -n "$errs" ]; then
            bad "mariadb-check reported problems:"; echo "$errs" | sed 's/^/         /'
        else
            ok "mariadb-check: no table reported a problem"
        fi
    fi

    local n
    n=$(sql "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME NOT IN ('mysql','sys','information_schema','performance_schema')")
    echo "  $n databases. Sites get database errors from the stop to the start (shutdown + copy of $(( ${DATA_KB:-0} / 1024 )) MB + package change)."
    echo "  Checks: $FAILS failed, $WARNS warning(s)."
}

# ----------------------------------------------------------------------------
# undo (used by the runner on a failure before the new server ran, and by --rollback)
# ----------------------------------------------------------------------------
restore_old() {   # data: keep | copy
    local from_full from to datadir copy
    from_full=$(state_get from_full); from=$(state_get from); to=$(state_get to)
    datadir=$(state_get datadir);     copy=$(state_get copy_dir)
    REPO_FILE=$(state_get repo_file)

    log "Restoring MariaDB $from_full"
    hold_watchdogs
    systemctl stop mariadb >/dev/null 2>&1
    wait_stopped || die "mariadbd does not stop"

    if [ -f "$WORK/repo/$(basename "$REPO_FILE")" ]; then
        cat "$WORK/repo/$(basename "$REPO_FILE")" > "$REPO_FILE"
        dnf -q clean expire-cache >/dev/null 2>&1
        log "  repository file put back"
    fi

    # packages back: the exact old versions, from the copies saved before the
    # upgrade ($WORK/rpms) when there, else from the repository
    local now name ver inst rpmf down= rel
    now=$(srv_ver)
    if [ -n "$now" ] && [ "$(major_of "$now")" != "$from" ]; then
        rpm -e --nodeps MariaDB-server || die "cannot remove MariaDB-server $now"
    fi
    while read -r name ver; do
        [ "$name" = MariaDB-server ] && continue
        inst=$(rpm -q --qf '%{VERSION}-%{RELEASE}' "$name" 2>/dev/null)
        [ "$inst" = "$ver" ] && continue
        rpmf=$(ls "$WORK/rpms/$name-$ver".*.rpm 2>/dev/null | head -1)
        down="$down ${rpmf:-$name-$ver}"
    done < "$WORK/packages"
    if [ -n "$down" ]; then
        log "  packages back to the old versions:$down"
        if ! dnf -y downgrade $down; then
            log "  exact versions not available, taking the newest $from ones"
            dnf -y distro-sync $(awk '$1 != "MariaDB-server" {print $1}' "$WORK/packages") || log "  WARNING: some packages stayed newer"
        fi
    fi
    if [ "$(major_of "$(srv_ver)")" != "$from" ]; then
        rel=$(awk '$1 == "MariaDB-server" {print $2}' "$WORK/packages")
        rpmf=$(ls "$WORK/rpms/MariaDB-server-$rel".*.rpm 2>/dev/null | head -1)
        if ! dnf -y install "${rpmf:-MariaDB-server-$rel}"; then
            log "  MariaDB-server-$rel not available, installing the newest $from"
            dnf -y install MariaDB-server || die "cannot install MariaDB-server $from - install it by hand; the data is untouched in $datadir${copy:+ (copy: $copy)}"
        fi
    fi

    if [ "$1" = copy ]; then
        [ -d "$copy" ] || die "data copy $copy is missing"
        local failed="$datadir.failed-$to-$(date +%Y%m%d%H%M%S)"
        mv "$datadir" "$failed" || die "cannot move $datadir aside"
        mv "$copy" "$datadir" || { mv "$failed" "$datadir"; die "cannot move $copy to $datadir"; }
        command -v restorecon >/dev/null && restorecon -R "$datadir" >/dev/null 2>&1
        log "  data copy put back; the data $to used is kept in $failed (delete it when no longer needed)"
        state_set failed_dir "$failed"
    fi

    # option files and drop-ins as they were
    if [ -d "$WORK/etc/my.cnf.d" ]; then
        find /etc/my.cnf.d -maxdepth 1 -name '*.rpmnew-*' -delete 2>/dev/null
        cp -a "$WORK/etc/my.cnf.d/." /etc/my.cnf.d/
        # what rpm -e saved of the newer package's files, now the same as ours
        local sv
        for sv in /etc/my.cnf.d/*.rpmsave; do
            [ -f "$sv" ] || continue
            [ -f "$WORK/etc/my.cnf.d/$(basename "${sv%.rpmsave}")" ] && rm -f "$sv"
        done
    fi
    [ -f "$WORK/etc/my.cnf" ] && cat "$WORK/etc/my.cnf" > /etc/my.cnf
    # changed package config files outside my.cnf.d (logrotate...) as they were
    if [ -f "$WORK/modified.list" ]; then
        local mf
        while read -r mf; do
            [ -n "$mf" ] && [ -f "$WORK/modified$mf" ] && cat "$WORK/modified$mf" > "$mf"
            rm -f "$mf.rpmnew-$to"
        done < "$WORK/modified.list"
    fi
    if [ -d "$WORK/etc/mariadb.service.d" ]; then
        mkdir -p /etc/systemd/system/mariadb.service.d
        cp -a "$WORK/etc/mariadb.service.d/." /etc/systemd/system/mariadb.service.d/
    fi
    systemctl daemon-reload
    systemctl enable mariadb >/dev/null 2>&1
    if started_behind_us; then stop_intruder "while the old version was put back" || die "mariadbd does not stop"; fi
    systemctl start mariadb || die "MariaDB $from does not start: journalctl -u mariadb, /var/log/mysqld.log"
    local v
    v=$(sql 'SELECT VERSION()')
    log "  running again: $v"
    ini_set "$from"
    restart_lib_users
}

# ----------------------------------------------------------------------------
# the upgrade itself (runs in the transient unit)
# ----------------------------------------------------------------------------
run_upgrade() {
    exec >>"$WORK/upgrade.log" 2>&1
    log "=== upgrade_mariadb.sh $VERSION_SCRIPT: upgrade run"
    local from to from_full datadir copy
    from=$(state_get from); to=$(state_get to); from_full=$(state_get from_full)
    datadir=$(state_get datadir); copy=$(state_get copy_dir)
    REPO_FILE=$(state_get repo_file); REPO_ID=$(state_get repo_id)

    state_set status running
    trap release_watchdogs EXIT
    # keep = the data folder was not opened by the new server; copy = it was
    # (something started it behind our back), so undoing needs the copy
    local early_data=keep

    # undo everything up to the point where the new server first ran
    fail_early() {
        log "ERROR: $*"
        if [ "$early_data" = copy ]; then
            log "Undoing with the data copy (the new server already opened the data)..."
        else
            log "Undoing (the data folder was not touched)..."
        fi
        state_set status failed
        if restore_old "$early_data"; then
            state_set status rolledback
            log "=== Back on MariaDB $from_full. Nothing was upgraded."
            # the new server never ran: the copy equals the data folder
            if [ "$early_data" = keep ] && [ -d "$copy" ]; then
                rm -rf --one-file-system "$copy" && log "The data copy $copy was not needed and is deleted."
            fi
        else
            log "=== Could not restore by itself. See above; the data in $datadir is untouched."
        fi
        exit 1
    }

    bash "$RQ/scripts/update/setup_mariadb_config.sh" || log "setup_mariadb_config.sh failed (continuing)"
    # the configuration as it is now (after the drop-in / pin) is what rollback restores
    mkdir -p "$WORK/etc" "$WORK/repo"
    cp -a /etc/my.cnf.d "$WORK/etc/"
    [ -f /etc/my.cnf ] && cp -a /etc/my.cnf "$WORK/etc/"
    [ -d /etc/systemd/system/mariadb.service.d ] && cp -a /etc/systemd/system/mariadb.service.d "$WORK/etc/"
    cp -a "$REPO_FILE" "$WORK/repo/"
    rpm -qa --qf '%{NAME} %{VERSION}-%{RELEASE}\n' 'MariaDB-*' 'galera*' | sort > "$WORK/packages"
    log "Saved option files, drop-ins, repository file and package list in $WORK"
    # the installed versions as rpm files, so a rollback gets exactly these back
    # (the repository may hold only the newest build of the old series by then)
    if dnf -q download --destdir "$WORK/rpms" $(awk '{print $1"-"$2}' "$WORK/packages") >/dev/null 2>&1; then
        log "Saved the current packages in $WORK/rpms for a rollback"
    else
        log "Could not download the current packages (a rollback would take the newest $from from the repository)"
    fi

    # 1. repository + download while the server still runs
    log "Pointing $REPO_FILE [$REPO_ID] at $to"
    switch_repo "$from" "$to"
    state_set step repo
    local pk
    pk=$(awk '{print $1}' "$WORK/packages" | tr '\n' ' ')
    log "Downloading the $to packages ($pk)"
    if ! dnf -y --setopt=keepcache=1 upgrade --downloadonly $pk; then
        cat "$WORK/repo/$(basename "$REPO_FILE")" > "$REPO_FILE"
        dnf -q clean expire-cache >/dev/null 2>&1
        state_set status failed
        log "=== Download failed: repository put back, nothing else changed."
        exit 1
    fi

    # 2. clean shutdown
    log "Slow shutdown (innodb_fast_shutdown=0) - sites lose the database from now on"
    mariadb -e 'SET GLOBAL innodb_fast_shutdown = 0' || log "  could not set innodb_fast_shutdown (continuing)"
    hold_watchdogs
    state_set stopped_at "$(date +%s)"
    systemctl stop mariadb
    wait_stopped || fail_early "mariadbd did not stop within an hour"
    STARTS_SEEN=$(starts_since_stop)
    log "Stopped"

    # 3. copy of the data folder
    log "Copying $datadir to $copy"
    cp -a "$datadir" "$copy" || { rm -rf "$copy"; fail_early "copy failed (disk full?)"; }
    local a b
    a=$(find "$datadir" -type f | wc -l); b=$(find "$copy" -type f | wc -l)
    [ "$a" = "$b" ] || fail_early "copy has $b files, the data folder $a"
    if started_behind_us; then
        # the copy may hold files of a running server: worthless
        stop_intruder "during the copy" || fail_early "mariadbd does not stop"
        rm -rf --one-file-system "$copy"
        fail_early "MariaDB was started during the copy (a watchdog?); the copy is deleted - stop whatever starts it and run the upgrade again"
    fi
    state_set step copied
    log "Copied ($a files, $(du -sh "$copy" | awk '{print $1}'))"

    # 4. packages
    # config files of the package that were changed here (digest differs)
    rpm -V --nomtime MariaDB-server 2>/dev/null | awk '$1 ~ /5/ && $2 == "c" {print $NF}' > "$WORK/modified.list"
    while read -r f; do
        [ -f "$f" ] && mkdir -p "$WORK/modified$(dirname "$f")" && cp -a "$f" "$WORK/modified$f"
    done < "$WORK/modified.list"
    log "Changed package config files: $(tr '\n' ' ' < "$WORK/modified.list")"
    if started_behind_us; then
        stop_intruder "during the copy" || fail_early "mariadbd does not stop"
        rm -rf --one-file-system "$copy"
        fail_early "MariaDB was started during the copy (a watchdog?); the copy is deleted - stop whatever starts it and run the upgrade again"
    fi
    log "Removing MariaDB-server $from_full (rpm -e --nodeps: the other packages stay)"
    rpm -e --nodeps MariaDB-server || fail_early "rpm -e MariaDB-server failed"
    state_set step removed
    log "Installing MariaDB-server $to"
    # one transaction: the new server and the rest of the series (dnf install
    # upgrades the packages that are installed)
    dnf -y --setopt=keepcache=1 install $pk || fail_early "dnf install of the $to packages failed"
    local now
    now=$(srv_ver)
    [ "$(major_of "$now")" = "$to" ] || fail_early "MariaDB-server is $now after the install"
    state_set step installed
    log "Installed: $(rpm -qa --qf '%{NAME}-%{VERSION} ' 'MariaDB-*' 'galera*')"
    if started_behind_us; then
        # it ran with the package's own option files and has opened the data
        early_data=copy
        state_set step started
        stop_intruder "right after the package change" || fail_early "mariadbd does not stop"
    fi

    # 5. option files: the ones that were changed here (rpm -V before the
    # removal) go back; package files nobody changed take the new version.
    # The package's own copy of a changed file is kept as <file>.rpmnew-<version>
    # (MariaDB reads only *.cnf). Groups named after the old version
    # ([mariadb-10.6], [mysqld-10.6]) are renamed, so what is in them still applies.
    local f cur fe
    fe=${from//./\\.}
    while read -r f; do
        [ -n "$f" ] || continue
        cur=$f
        if [ -f "$cur" ] && ! cmp -s "$WORK/modified$f" "$cur"; then
            cp -a "$cur" "$cur.rpmnew-$to"
            cat "$WORK/modified$f" > "$cur"
            log "  $cur: changed here, kept (the package's new one is $(basename "$cur").rpmnew-$to)"
        elif [ ! -e "$cur" ]; then
            cp -a "$WORK/modified$f" "$cur"
            log "  $cur put back"
        fi
        [ -f "$cur.rpmsave" ] && cmp -s "$cur.rpmsave" "$cur" && rm -f "$cur.rpmsave"
        if grep -qE "^\[(mariadb|mysqld)-$fe\]" "$cur"; then
            sed -i -E "s/^\[(mariadb|mysqld)-$fe\]/[\1-$to]/" "$cur"
            log "  $cur: group [mariadb-$from] / [mysqld-$from] renamed to $to"
        fi
    done < "$WORK/modified.list"
    bash "$RQ/scripts/update/setup_mariadb_config.sh" --quiet

    # 6. does the new server accept the option files?
    local chk
    chk=$(/usr/sbin/mariadbd --help --verbose --user=mysql 2>&1 >/dev/null | grep -E '\[ERROR\]|unknown (variable|option)')
    if [ -n "$chk" ]; then
        log "$chk"
        fail_early "MariaDB $to refuses the option files"
    fi
    log "Option files accepted by mariadbd $now"

    # 7. start (from here on the data has the new format: rollback = the copy)
    systemctl daemon-reload
    systemctl enable mariadb >/dev/null 2>&1
    state_set step started
    if started_behind_us; then stop_intruder "before the start" || fail_early "mariadbd does not stop"; fi
    log "Starting MariaDB $now"
    if ! systemctl start mariadb; then
        journalctl -u mariadb -n 40 --no-pager
        tail -n 40 /var/log/mysqld.log 2>/dev/null
        log "ERROR: MariaDB $to does not start - rolling back to $from_full with the data copy"
        state_set status failed
        if restore_old copy; then
            state_set status rolledback
            log "=== Rolled back to MariaDB $from_full."
        else
            log "=== Rollback did not finish: see above. Data copy: $copy"
        fi
        exit 1
    fi
    local down=$(( $(date +%s) - $(state_get stopped_at) ))
    log "Running: $(sql 'SELECT VERSION()') (database was down ${down} s)"

    # 8. mariadb-upgrade
    log "mariadb-upgrade"
    if ! mariadb-upgrade --silent; then
        log "WARNING: mariadb-upgrade reported a problem (see above). The server runs; check, or go back with --rollback"
        state_set upgrade_warning 1
    fi

    # 9. a quick test
    local t="reqad_upg_$$" r
    r=$(mariadb -NB 2>&1 <<SQL
CREATE DATABASE \`$t\`;
CREATE TABLE \`$t\`.t (id INT AUTO_INCREMENT PRIMARY KEY, ts TIMESTAMP, s VARCHAR(20)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO \`$t\`.t (s) VALUES ('ok');
SELECT s, ts IS NOT NULL, @@explicit_defaults_for_timestamp FROM \`$t\`.t;
DROP DATABASE \`$t\`;
SQL
)
    log "Test table: $(echo "$r" | tr '\t\n' '  ')"
    if ! echo "$r" | grep -qE '^ok[[:space:]]+1[[:space:]]+0'; then
        log "WARNING: the test table did not answer as expected"
        echo "$r" | grep -qE '^ok[[:space:]]+[01][[:space:]]+1' && \
            log "  explicit_defaults_for_timestamp is 1, the option files say 0: the server does not run with them - systemctl restart mariadb"
    fi

    restart_lib_users
    ini_set "$to"
    state_set status done
    state_set done_at "$(date +%s)"
    log "=== MariaDB $from_full -> $now done. Data copy kept in $copy:"
    log "    go back:      $0 --rollback"
    log "    once fine:    $0 --remove-copy   (after a week or so)"
    exit 0
}

run_rollback() {
    exec >>"$WORK/upgrade.log" 2>&1
    log "=== upgrade_mariadb.sh $VERSION_SCRIPT: rollback run"
    trap release_watchdogs EXIT
    local step data=keep
    step=$(state_get step)
    [ "$step" = started ] && data=copy
    if restore_old "$data"; then
        state_set status rolledback
        log "=== Rolled back to MariaDB $(state_get from_full)."
        exit 0
    fi
    exit 1
}

# follow a run of the transient unit in the terminal
follow() {   # unit
    local unit=$1 log=$WORK/upgrade.log
    echo "Running in the background as $unit; following $log"
    echo "(Ctrl-C only stops following - the run goes on. Follow again: tail -f $log)"
    tail -n +1 -F "$log" 2>/dev/null &
    local tp=$!
    trap 'kill $tp 2>/dev/null; echo; echo "Stopped following. The run continues: tail -f '"$log"'"; exit 130' INT
    sleep 1
    while systemctl is-active -q "$unit" 2>/dev/null; do
        sleep 2
    done
    sleep 1
    kill $tp 2>/dev/null
    wait $tp 2>/dev/null
    trap - INT
    echo
    echo "Result: $(state_get status)"
    [ "$(state_get status)" = done ] || [ "$(state_get status)" = rolledback ]
}

start_unit() {   # mode
    local unit="$UNIT"
    systemctl reset-failed "$unit" >/dev/null 2>&1
    systemd-run --quiet --unit="$unit" --collect --setenv=HOME=/root \
        -p KillMode=process -p TimeoutStopSec=infinity \
        /bin/bash "$(readlink -f "$0")" "--run-$1=$WORK" || { echo "systemd-run failed" >&2; exit 1; }
    follow "$unit"
}

confirm() {   # question
    [ "$YES" = 1 ] && return 0
    local ans
    read -r -p "$1 Type yes to go on: " ans
    [ "$ans" = yes ]
}

# ----------------------------------------------------------------------------
case "$MODE" in
run-upgrade)  run_upgrade ;;
run-rollback) run_rollback ;;

status)
    WORK=$(latest_work)
    [ -n "$WORK" ] || { echo "No upgrade run on this server."; exit 0; }
    echo "Last run: $WORK"
    sed 's/^/  /' "$WORK/state"
    echo "  installed now: $(srv_ver)"
    ;;

check)
    prechecks
    [ "$FAILS" = 0 ]; exit $?
    ;;

upgrade)
    exec 9>"$LOCK"; flock -n 9 || { echo "Another upgrade_mariadb.sh is running" >&2; exit 1; }
    systemctl is-active -q "$UNIT" && { echo "$UNIT is running already" >&2; exit 1; }
    ALREADY=0
    prechecks
    [ "$ALREADY" = 1 ] && exit 0
    if [ "$FAILS" != 0 ]; then
        echo "Fix the failed checks first. Nothing was changed."
        exit 1
    fi
    echo
    echo "This will upgrade MariaDB $CUR to $NEW_AVAIL:"
    echo "  - repository $REPO_FILE -> $TO, packages downloaded first"
    echo "  - slow shutdown, copy of $DATADIR to $COPY_DIR"
    echo "  - MariaDB-server replaced, start, mariadb-upgrade"
    confirm "Sites will lose the database for a few minutes." || { echo "Nothing was changed."; exit 1; }
    WORK=/root/reqad-mariadb-upgrade-$(date +%Y%m%d-%H%M%S)
    mkdir -m 0700 "$WORK" || exit 1
    cat > "$WORK/state" <<EOF
from=$FROM
from_full=$CUR
to=$TO
datadir=$DATADIR
copy_dir=$COPY_DIR
repo_file=$REPO_FILE
repo_id=$REPO_ID
step=none
status=starting
EOF
    start_unit upgrade
    ;;

rollback)
    exec 9>"$LOCK"; flock -n 9 || { echo "Another upgrade_mariadb.sh is running" >&2; exit 1; }
    WORK=$(latest_work)
    [ -n "$WORK" ] && [ -f "$WORK/state" ] || { echo "No upgrade run to roll back." >&2; exit 1; }
    st=$(state_get status); step=$(state_get step)
    case "$st" in
        rolledback) echo "The last run ($WORK) was rolled back already."; exit 0 ;;
        copy_removed) echo "The data copy of the last run was removed: no rollback possible." >&2; exit 1 ;;
        running|starting) systemctl is-active -q "$UNIT" && { echo "The upgrade is still running." >&2; exit 1; } ;;
    esac
    copy=$(state_get copy_dir)
    if [ "$step" = started ] && [ ! -d "$copy" ]; then
        echo "The data copy $copy is missing: no rollback possible." >&2; exit 1
    fi
    echo "Roll back to MariaDB $(state_get from_full) (run $WORK, now $(srv_ver))."
    if [ "$step" = started ]; then
        echo "The data goes back to the copy made before the upgrade:"
        echo "everything written to the databases since then is LOST (the newer data is kept aside)."
        if [ -n "$(state_get done_at)" ]; then
            echo "The upgrade finished $(( ($(date +%s) - $(state_get done_at)) / 60 )) minutes ago."
        fi
    fi
    confirm "Sites will lose the database for a few minutes." || { echo "Nothing was changed."; exit 1; }
    start_unit rollback
    ;;

removecopy)
    WORK=$(latest_work)
    [ -n "$WORK" ] && [ -f "$WORK/state" ] || { echo "No upgrade run." >&2; exit 1; }
    copy=$(state_get copy_dir); to=$(state_get to)
    [ "$(state_get status)" = done ] || { echo "The last run is not a finished upgrade (status $(state_get status))." >&2; exit 1; }
    [ "$(major_of "$(srv_ver)")" = "$to" ] || { echo "MariaDB-server is not $to." >&2; exit 1; }
    [ -d "$copy" ] || { echo "$copy is gone already."; state_set status copy_removed; exit 0; }
    echo "Delete the data copy $copy ($(du -sh "$copy" | awk '{print $1}'))? After this, --rollback is no longer possible."
    confirm "" || { echo "Nothing was changed."; exit 1; }
    rm -rf --one-file-system "$copy" && state_set status copy_removed && echo "Deleted."
    ;;
esac
