#!/bin/bash
# Stop processes for the panel's Processes page (/processes/). Runs as root
# (sudo -n from processes_stop_run() in modules/functions.php).
#
#   process_stop.sh <pid> <start>   one process, named by its pid AND its start
#                                   time (field 22 of /proc/<pid>/stat), so a
#                                   pid used again by a new process is never hit
#   process_stop.sh --user <name>   every process of a hosting account (uid 1000+)
#
# TERM first; whatever is still there after 5 seconds gets KILL. Only the
# processes found at the start are signalled: a PHP-FPM master that starts
# new workers for the account in the meantime is left alone.
# Prints "term N" (stopped), "kill N" (some needed KILL) or "gone 0".
export PATH=/usr/sbin:/usr/bin:/sbin:/bin

# "<start> <flags>" of a pid, nothing when it is gone (or a zombie: it has
# ended, only its parent has not collected it yet)
info_of() {
	local s
	s=$(cat "/proc/$1/stat" 2>/dev/null) || return
	s=${s##*) }
	# shellcheck disable=SC2086
	set -- $s                       # $1 = field 3 (state)
	[ "$1" = "Z" ] && return
	echo "${20} ${7}"
}

alive() {                           # $1 = pid:start
	local i
	i=$(info_of "${1%%:*}")
	[ -n "$i" ] && [ "${i%% *}" = "${1##*:}" ]
}

targets=()
if [ "$1" = "--user" ]; then
	u=$2
	[[ $u =~ ^[a-z_][a-z0-9_.-]{0,31}$ ]] || { echo "Not a valid user name."; exit 2; }
	uid=$(id -u -- "$u" 2>/dev/null) || { echo "There is no user $u."; exit 2; }
	if (( uid < 1000 || uid >= 60000 )); then
		echo "$u is not a hosting account."; exit 3
	fi
	for p in $(pgrep -u "$uid"); do
		i=$(info_of "$p")
		[ -n "$i" ] && targets+=("$p:${i%% *}")
	done
else
	pid=$1 start=$2
	[[ $pid =~ ^[0-9]+$ && $start =~ ^[0-9]+$ ]] || { echo "Give a process number and its start time."; exit 2; }
	(( pid > 1 )) || { echo "Process 1 (systemd) cannot be stopped."; exit 3; }
	i=$(info_of "$pid")
	if [ -z "$i" ] || [ "${i%% *}" != "$start" ]; then
		echo "gone 0"; exit 0
	fi
	if (( ${i##* } & 0x00200000 )); then
		echo "Process $pid is a kernel thread, which cannot be stopped."; exit 3
	fi
	targets=("$pid:$start")
fi

sent=0
for t in "${targets[@]}"; do
	alive "$t" && kill -TERM "${t%%:*}" 2>/dev/null && sent=$((sent + 1))
done
if (( sent == 0 )); then
	echo "gone 0"; exit 0
fi

for _ in $(seq 1 20); do
	left=0
	for t in "${targets[@]}"; do alive "$t" && left=$((left + 1)); done
	if (( left == 0 )); then
		echo "term $sent"; exit 0
	fi
	sleep 0.25
done

for t in "${targets[@]}"; do
	alive "$t" && kill -KILL "${t%%:*}" 2>/dev/null
done
echo "kill $sent"
exit 0
