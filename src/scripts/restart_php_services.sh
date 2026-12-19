#!/bin/bash
# Restart every running PHP service so it loads the PHP now on disk,
# e.g. after a PHP (or OpenSSL...) security update.
#
#   restart_php_services.sh               restart all of them
#   restart_php_services.sh --stale       only those still running replaced
#                                         (deleted) binaries or libraries
#   restart_php_services.sh -n|--dry-run  list what would be restarted
#   restart_php_services.sh --no-httpd    leave httpd alone
#
# What is restarted (only units that are running now):
#   - every service whose program is php-fpm: php-fpm (distro), phpNN-php-fpm
#     (remi), reqad-php-fpm (2087), reqad-account-php-fpm (2083),
#     reqad-reseller-php-fpm (2085) and any add-on's pool
#   - every service whose program is the php CLI (reqad-account-broker,
#     reqad-reseller-broker...)
#   - httpd, when it is running (mod_php, Apache behind nginx)
# Units are found by what they run, so a new pool needs no change here.
# Transient units (background jobs: WordPress updates, imports, restores...)
# are never touched.
#
# Each config is tested first (php-fpm -t, httpd -t); a unit whose test fails
# is NOT restarted, so a broken config never takes a running service down.
# Order: site pools, httpd, then the panels' own services.
#
# Run as root. When it is started from inside one of these services (e.g. a
# panel's shell_exec), it moves itself into a transient unit first, so the
# restart does not kill it halfway.

PATH=/usr/sbin:/usr/bin:/sbin:/bin
SELF=$(readlink -f "$0")
MAX_WAIT=900

STALE=0
DRY=0
HTTPD=1
for a in "$@"; do
    case "$a" in
        --stale) STALE=1 ;;
        -n|--dry-run) DRY=1 ;;
        --no-httpd) HTTPD=0 ;;
        -h|--help) sed -n '2,/^$/s/^# \{0,1\}//p' "$SELF"; exit 0 ;;
        *) echo "unknown option: $a (see --help)" >&2; exit 2 ;;
    esac
done

if [ "$(id -u)" != 0 ]; then
    echo "run this as root" >&2
    exit 1
fi

log() { logger -t reqad-php-restart -- "$*" 2>/dev/null; }

# argv of a unit's (first) ExecStart, one word per line
unit_argv() {
    systemctl show -p ExecStart --value "$1" 2>/dev/null \
        | sed -n 's/.*argv\[\]=\([^;]*\) ;.*/\1/p' | head -1 | tr -s ' ' '\n' | sed '/^$/d'
}

# fpm | cli | (nothing) - what kind of PHP a unit runs
unit_kind() {
    local bin
    bin=$(unit_argv "$1" | head -1)
    case "$(basename "$bin" 2>/dev/null)" in
        php-fpm*) echo fpm ;;
        php|php[0-9]*) echo cli ;;
    esac
}

# True when the unit's main process still maps a program or library that was
# replaced on disk since it started.
unit_stale() {
    local pid
    pid=$(systemctl show -p MainPID --value "$1" 2>/dev/null)
    [ -n "$pid" ] && [ "$pid" != 0 ] || return 1
    grep -Eq '(\.so[.0-9]*|/s?bin/[^/ ]+) \(deleted\)$' "/proc/$pid/maps" 2>/dev/null
}

# Test a unit's config / binary without touching the running service.
# Prints the test's output on failure.
unit_test() {
    local u=$1 kind=$2 out rc
    local -a argv opts
    if [ "$kind" = httpd ]; then
        out=$(httpd -t 2>&1); rc=$?
    else
        mapfile -t argv < <(unit_argv "$u")
        if [ "$kind" = fpm ]; then
            # same options as the service, minus the foreground switches
            for a in "${argv[@]:1}"; do
                case "$a" in --nodaemonize|-F|--force-stderr|-O) ;; *) opts+=("$a") ;; esac
            done
            out=$("${argv[0]}" "${opts[@]}" -t 2>&1); rc=$?
        else
            # php CLI: its own -c/-n/-d options, then just start PHP once
            local i=1 n=${#argv[@]}
            while [ "$i" -lt "$n" ]; do
                case "${argv[$i]}" in
                    -c|-d) opts+=("${argv[$i]}" "${argv[$((i+1))]}"); i=$((i+2)) ;;
                    -n) opts+=(-n); i=$((i+1)) ;;
                    *) break ;;
                esac
            done
            out=$("${argv[0]}" "${opts[@]}" -r 'exit(0);' 2>&1); rc=$?
        fi
    fi
    [ "$rc" = 0 ] && return 0
    echo "$out" | tail -5 | sed 's/^/    /'
    return 1
}

# True while dnf/yum/rpm runs inside one of the units (the PHP Modules page
# runs dnf inside reqad-php-fpm: restarting it would kill the transaction).
pkg_busy() {
    local u cg f pid
    for u in $UNITS; do
        cg=$(systemctl show -p ControlGroup --value "$u" 2>/dev/null)
        [ -n "$cg" ] || continue
        for f in "/sys/fs/cgroup/systemd$cg/cgroup.procs" "/sys/fs/cgroup$cg/cgroup.procs"; do
            [ -r "$f" ] || continue
            while read -r pid; do
                case "$(cat "/proc/$pid/comm" 2>/dev/null)" in
                    dnf|yum|rpm|dnf-automatic) return 0 ;;
                esac
            done < "$f"
        done
    done
    return 1
}

# ---- find the units --------------------------------------------------------
SITE=""; PANEL=""; HTTPD_UNIT=""
declare -A KIND
while read -r u; do
    [ -n "$u" ] || continue
    [ "$(systemctl show -p Transient --value "$u" 2>/dev/null)" = yes ] && continue
    k=$(unit_kind "$u")
    [ -n "$k" ] || continue
    [ "$STALE" = 1 ] && ! unit_stale "$u" && continue
    KIND[$u]=$k
    case "$u" in
        reqad*) PANEL="$PANEL $u" ;;
        *) SITE="$SITE $u" ;;
    esac
done < <(systemctl list-units --type=service --state=running --no-legend --plain 2>/dev/null | awk '{print $1}')

if [ "$HTTPD" = 1 ] && systemctl is-active --quiet httpd.service; then
    if [ "$STALE" = 0 ] || unit_stale httpd.service; then
        HTTPD_UNIT=httpd.service
        KIND[httpd.service]=httpd
    fi
fi

UNITS=$(echo $SITE $HTTPD_UNIT $PANEL)
if [ -z "$UNITS" ]; then
    if [ "$STALE" = 1 ]; then
        echo "no running PHP service uses replaced files; nothing to restart"
    else
        echo "no running PHP service found"
    fi
    exit 0
fi

if [ "$DRY" = 1 ]; then
    echo "would restart (in this order):"
    for u in $UNITS; do echo "  $u"; done
    exit 0
fi

# ---- started inside one of them? move out first ----------------------------
for u in $UNITS; do
    if grep -q "/$u\$" /proc/$$/cgroup 2>/dev/null; then
        args=()
        [ "$STALE" = 1 ] && args+=(--stale)
        [ "$HTTPD" = 0 ] && args+=(--no-httpd)
        unit="reqad-php-restart-$(date +%s)-$$"
        systemd-run --quiet --collect --unit="$unit" \
            --description="Restart PHP services" /bin/bash "$SELF" "${args[@]}" || exit 1
        echo "running inside $u: continuing as unit $unit (journalctl -u $unit)"
        exit 0
    fi
done

# ---- wait for a package manager running inside them ------------------------
waited=0
while pkg_busy && [ "$waited" -lt "$MAX_WAIT" ]; do
    [ "$waited" = 0 ] && echo "a package manager is running inside a PHP service; waiting for it..."
    sleep 3
    waited=$((waited + 3))
done
if pkg_busy; then
    echo "a package manager still runs inside one of: $UNITS (after ${MAX_WAIT}s); nothing restarted" >&2
    exit 1
fi

# ---- restart ---------------------------------------------------------------
fail=0
for u in $UNITS; do
    if ! unit_test "$u" "${KIND[$u]}"; then
        echo "SKIPPED $u: its config test failed (output above); the running service was left as it is" >&2
        log "skipped $u: config test failed"
        fail=1
        continue
    fi
    if systemctl restart "$u" && sleep 1 && systemctl is-active --quiet "$u"; then
        echo "restarted $u"
        log "restarted $u"
    else
        echo "FAILED  $u did not come back: systemctl status $u / journalctl -u $u -n 50" >&2
        log "restart of $u failed"
        fail=1
    fi
done
exit $fail
