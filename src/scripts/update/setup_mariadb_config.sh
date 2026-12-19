#!/bin/bash
# Reqad's own settings for MariaDB that must survive package updates and
# major-version upgrades.
#
# 1. Open files: LimitNOFILE=512231 in a systemd drop-in,
#    /etc/systemd/system/mariadb.service.d/reqad.conf. The installer used to
#    sed the packaged unit file (/usr/lib/systemd/system/mariadb.service), which
#    every MariaDB update replaces - servers fell back to 32768 without anyone
#    noticing (table_open_cache 32000 needs more). The drop-in sorts after the
#    package's own migrated-from-my.cnf-settings.conf, so it wins. A higher
#    limit already in effect (or infinity) is kept. Takes effect at MariaDB's
#    next restart: this script never restarts it.
#
# 2. explicit_defaults_for_timestamp = 0 under [mysqld] in server.cnf, unless
#    the option files set it already. 0 is the default up to 10.9; 10.10 and
#    later default to 1, which changes how TIMESTAMP columns without a DEFAULT
#    behave for old applications. Pinning it keeps a later upgrade invisible to
#    the sites. Nothing changes on 10.6 (same value).
#
# 3. csf.pignore: exe:/usr/sbin/mariadbd (the server binary's name since 10.5;
#    the installer only listed /usr/sbin/mysqld). lfd is restarted when added.
#
# Safe to re-run; no-op on a server without MariaDB.
# Usage: setup_mariadb_config.sh [--dry-run] [--quiet]

if [ "$(id -u)" -ne 0 ]; then
    echo "This script must be run as root"
    exit 1
fi

DRY=0; QUIET=0
for a in "$@"; do
    case "$a" in
        --dry-run) DRY=1 ;;
        --quiet)   QUIET=1 ;;
        *) echo "Usage: $0 [--dry-run] [--quiet]"; exit 2 ;;
    esac
done

say() { [ "$QUIET" = 1 ] || echo "$@"; }

NOFILE=512231
DROPIN_DIR=/etc/systemd/system/mariadb.service.d
DROPIN=$DROPIN_DIR/reqad.conf

if [ ! -f /usr/lib/systemd/system/mariadb.service ] && [ ! -f /etc/systemd/system/mariadb.service ]; then
    say "MariaDB config: no mariadb.service here, nothing to do"
    exit 0
fi

changed_unit=0

# ---- 1. LimitNOFILE drop-in ------------------------------------------------
if [ -f "$DROPIN" ]; then
    say "MariaDB config: $DROPIN already there (kept as it is)"
else
    cur=$(systemctl show mariadb -p LimitNOFILE --value 2>/dev/null)
    want=$NOFILE
    if [ "$cur" = "infinity" ]; then
        want=infinity
    elif [[ "$cur" =~ ^[0-9]+$ ]] && [ "$cur" -gt "$NOFILE" ]; then
        want=$cur
    fi
    if [ "$DRY" = 1 ]; then
        say "MariaDB config: would write $DROPIN with LimitNOFILE=$want (now ${cur:-unknown})"
    else
        mkdir -p "$DROPIN_DIR"
        cat > "$DROPIN" <<EOF
# Written by Reqad (scripts/update/setup_mariadb_config.sh): open files for
# MariaDB. Kept in a drop-in so package updates do not undo it; the packaged
# unit file is replaced by every MariaDB update. Change the value here if needed.
[Service]
LimitNOFILE=$want
EOF
        chmod 0644 "$DROPIN"
        changed_unit=1
        if [ "$want" = "$cur" ]; then
            say "MariaDB config: wrote $DROPIN (LimitNOFILE=$want, already in effect)"
        else
            say "MariaDB config: wrote $DROPIN (LimitNOFILE=$want, was ${cur:-unknown}; applies at MariaDB's next restart)"
        fi
    fi
fi
if [ "$changed_unit" = 1 ]; then
    systemctl daemon-reload
fi

# ---- 2. explicit_defaults_for_timestamp ------------------------------------
if my_print_defaults --mysqld 2>/dev/null | grep -qiE '^--explicit[-_]defaults[-_]for[-_]timestamp(=|$)'; then
    say "MariaDB config: explicit_defaults_for_timestamp already set in the option files (kept)"
else
    CNF=
    for f in /etc/my.cnf.d/server.cnf /etc/my.cnf.d/mariadb-server.cnf; do
        [ -f "$f" ] && { CNF=$f; break; }
    done
    if [ -z "$CNF" ]; then
        say "MariaDB config: no server.cnf / mariadb-server.cnf in /etc/my.cnf.d - explicit_defaults_for_timestamp not pinned"
    elif [ "$DRY" = 1 ]; then
        say "MariaDB config: would add explicit_defaults_for_timestamp = 0 under [mysqld] in $CNF"
    else
        line1='# Reqad: TIMESTAMP columns behave as before MariaDB 10.10 (setup_mariadb_config.sh)'
        line2='explicit_defaults_for_timestamp = 0'
        if grep -q '^\[mysqld\][[:space:]]*$' "$CNF"; then
            # right under the first [mysqld] line
            awk -v l1="$line1" -v l2="$line2" '
                !done && /^\[mysqld\][[:space:]]*$/ { print; print l1; print l2; done=1; next }
                { print }' "$CNF" > "$CNF.reqad-tmp" && cat "$CNF.reqad-tmp" > "$CNF"
            rm -f "$CNF.reqad-tmp"
        else
            printf '\n[mysqld]\n%s\n%s\n' "$line1" "$line2" >> "$CNF"
        fi
        say "MariaDB config: added explicit_defaults_for_timestamp = 0 to $CNF (same as the current default on 10.6)"
    fi
fi

# ---- 3. csf.pignore ---------------------------------------------------------
PIG=/etc/csf/csf.pignore
if [ -f "$PIG" ]; then
    if grep -qx 'exe:/usr/sbin/mariadbd' "$PIG"; then
        say "MariaDB config: csf.pignore already has exe:/usr/sbin/mariadbd"
    elif [ "$DRY" = 1 ]; then
        say "MariaDB config: would add exe:/usr/sbin/mariadbd to $PIG and restart lfd"
    else
        [ -n "$(tail -c1 "$PIG")" ] && echo >> "$PIG"
        echo 'exe:/usr/sbin/mariadbd' >> "$PIG"
        systemctl try-restart lfd >/dev/null 2>&1
        say "MariaDB config: added exe:/usr/sbin/mariadbd to $PIG, lfd restarted"
    fi
fi

exit 0
