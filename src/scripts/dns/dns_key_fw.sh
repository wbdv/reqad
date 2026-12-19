#!/bin/bash
#
# dns_key_fw.sh - let the addresses of the DNS API keys reach the panel port.
#
# Other servers keep their zones here through https://<host>:2087/pdns
# (Settings > DNS Settings > API keys, app/functions/dns_keys.php). A key
# with addresses is only of use when those addresses get through csf to
# 2087 - also when the panel's firewall allowlist has taken 2087 out of
# TCP_IN. One csf.allow rule per address or network:
#
#   tcp|in|d=2087|s=203.0.113.7 # reqad-dns-key #12 ns-client
#
#   dns_key_fw.sh sync [<cidr>[,<note>]]...
#
# A full sync, not add/remove (same pattern as sync_mysql_remote_fw.sh):
# every tagged line is rewritten from the arguments (the active keys of an
# enabled DNS API, dns_key_fw_sync()), so a revoked or expired key's rule
# goes at the next sync. Lines without the tag are never touched. No
# arguments = no rules.
#
# Prints one status word: nocsf | unchanged | updated | error
#
# Run as root (the panel calls it via sudo, `reqad dns check` from cron).

CSF_ALLOW=/etc/csf/csf.allow
TAG='# reqad-dns-key'
PORT=2087

if [ "$EUID" -ne 0 ]; then echo "error"; echo "must run as root" >&2; exit 1; fi
[ "${1:-}" = "sync" ] || { echo "error"; echo "usage: $0 sync [<cidr>[,<note>]]..." >&2; exit 1; }
shift

if [ ! -f "$CSF_ALLOW" ] || ! command -v csf >/dev/null 2>&1; then
	echo "nocsf"
	exit 0
fi

valid_ipv4() {
	[[ "$1" =~ ^([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})(/([0-9]{1,2}))?$ ]] || return 1
	local o
	for o in "${BASH_REMATCH[@]:1:4}"; do (( 10#$o <= 255 )) || return 1; done
	[ -z "${BASH_REMATCH[6]}" ] || (( 10#${BASH_REMATCH[6]} >= 1 && 10#${BASH_REMATCH[6]} <= 32 ))
}
valid_ipv6() {
	[[ "$1" == *:* && "$1" =~ ^[0-9A-Fa-f:.]{2,45}(/([0-9]{1,3}))?$ ]] || return 1
	[ -z "${BASH_REMATCH[2]}" ] || (( 10#${BASH_REMATCH[2]} >= 1 && 10#${BASH_REMATCH[2]} <= 128 ))
}

tmp=$(mktemp) || { echo "error"; exit 1; }
trap 'rm -f "$tmp"' EXIT

grep -vF "$TAG" "$CSF_ALLOW" > "$tmp"
declare -A seen
for arg in "$@"; do
	cidr=${arg%%,*}
	note=''
	[ "$cidr" != "$arg" ] && note=${arg#*,}
	note=$(printf '%s' "$note" | tr -cd 'A-Za-z0-9 ._:()@#/-' | cut -c1-60)
	if ! valid_ipv4 "$cidr" && ! valid_ipv6 "$cidr"; then
		echo "error"; echo "not an address or network: $cidr" >&2; exit 1
	fi
	[ -n "${seen[$cidr]}" ] && continue
	seen[$cidr]=1
	echo "tcp|in|d=${PORT}|s=${cidr} ${TAG}${note:+ $note}" >> "$tmp"
done

if cmp -s "$tmp" "$CSF_ALLOW"; then
	echo "unchanged"
	exit 0
fi

# Write in place so csf.allow keeps its owner, mode and inode.
cat "$tmp" > "$CSF_ALLOW"
if csf -r >/dev/null 2>&1; then
	echo "updated"
else
	echo "error"; echo "csf -r failed" >&2; exit 1
fi
