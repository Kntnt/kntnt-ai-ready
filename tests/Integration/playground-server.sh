# Own the complete process group of one Playground server for an HTTP harness.
# Source this helper from a Bash 5+ harness; requires ps, awk and sleep. Both
# functions are safe under set -euo pipefail and run in the sourcing shell.
#
# start_playground_server LOG COMMAND... runs COMMAND in the background with its
# output in LOG, as the leader of a new process group, and sets
# PLAYGROUND_SERVER_PID to the leader, which is also the group ID.
#
# stop_playground_server [GRACE] stops every process of that group: SIGTERM,
# GRACE seconds (default 10), then SIGKILL. Stopping only the npm launcher is
# not enough, since npm does not always pass the signal on to the CLI child
# that holds the port. Returns 0 once no process of the group runs, also when
# nothing was started or it is already stopped, and 1 when one outlives SIGKILL.

PLAYGROUND_SERVER_PID=""

# Start the server command in its own process group. Job control gives the
# background job that group, so a terminal's SIGINT reaches only the harness,
# whose exit trap then stops the server. With job control on, Bash no longer
# reads a background job's input from /dev/null, so the redirection does; a
# server reading the terminal from a background group would be stopped.
start_playground_server() {

	local log="$1"
	shift

	set -m
	"$@" </dev/null >"$log" 2>&1 &
	PLAYGROUND_SERVER_PID=$!
	set +m

}

# Stop every process of the server's group and reap the launcher.
stop_playground_server() {

	local grace="${1:-10}"
	local group="$PLAYGROUND_SERVER_PID"
	[[ -n "$group" ]] || return 0
	PLAYGROUND_SERVER_PID=""

	# Ask the launcher and its children alike to stop; escalate after the grace.
	kill -TERM -- "-$group" 2>/dev/null || true
	if ! await_playground_group "$group" "$grace"; then
		kill -KILL -- "-$group" 2>/dev/null || true
		if ! await_playground_group "$group" "$grace"; then
			echo "Error: Playground process group ${group} is still running." >&2
			return 1
		fi
	fi

	wait "$group" 2>/dev/null || true

}

# Wait at most the given seconds for the group to have no running process.
await_playground_group() {

	local group="$1"
	local polls=$(($2 * 10))

	while playground_group_running "$group"; do
		((polls-- > 0)) || return 1
		sleep 0.1
	done

}

# Report whether a process of the group still runs. ps decides, not kill -0:
# Darwin answers EPERM rather than ESRCH for a group that holds only zombies.
playground_group_running() {
	ps -A -o pgid=,stat= | awk -v group="$1" '$1 == group && $2 !~ /^Z/ { found = 1 } END { exit !found }'
}
