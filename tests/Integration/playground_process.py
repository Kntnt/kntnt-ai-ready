"""Stop an owned Playground group even when npm exits before its CLI child.

Call only for a worker started with start_new_session=True. The complete group
gets a bounded grace period before SIGKILL; the launcher is always reaped.

A group counts as stopped once no live member remains. Linux reports ESRCH only
after every zombie member has been reaped, while Darwin's killpg skips zombies
and answers EPERM for a group that holds nothing else: an exited launcher not
yet reaped here, or an orphaned child not yet reaped by launchd.

Importing this module makes SIGTERM raise SystemExit. The worker runs in its
own session, out of reach of a signal sent to the harness or its group, and
Python's default SIGTERM action ends the harness without running the finally
block that calls stop_worker().
"""

import os
import signal
import subprocess
import time


def exit_on_terminate(signal_number, frame):
    """Unwind through the caller's finally blocks instead of dying at once."""
    raise SystemExit(128 + signal_number)


signal.signal(signal.SIGTERM, exit_on_terminate)


def signal_group(pgid, signal_number):
    """Signal the group; return whether it still had a live member.

    Signal 0 only probes. EPERM stays an error while a live member exists, for
    example one running under another user.
    """
    try:
        os.killpg(pgid, signal_number)
    except ProcessLookupError:
        return False
    except PermissionError:
        if has_live_member(pgid):
            raise
        return False
    return True


def has_live_member(pgid):
    """Return whether any process of the group is still running, not a zombie."""
    listing = subprocess.run(["ps", "-A", "-o", "pgid=,stat="], capture_output=True, text=True, check=True).stdout
    for line in listing.splitlines():
        group, state = line.split()
        if int(group) == pgid and not state.startswith("Z"):
            return True
    return False


def stop_worker(worker, grace_seconds=5):
    """Bound the whole group's lifetime rather than only the npm launcher's."""
    # Ask every owned process to stop, including children of an exited launcher.
    if not signal_group(worker.pid, signal.SIGTERM):
        worker.wait(timeout=grace_seconds)
        return

    # Reap the launcher while checking whether its complete group has gone.
    deadline = time.monotonic() + grace_seconds
    while True:
        worker.poll()
        if not signal_group(worker.pid, 0):
            break
        if time.monotonic() >= deadline:
            signal_group(worker.pid, signal.SIGKILL)
            break
        time.sleep(0.05)

    worker.wait(timeout=grace_seconds)

    # SIGKILL is asynchronous; wait for child exit before releasing its port.
    deadline = time.monotonic() + grace_seconds
    while signal_group(worker.pid, 0):
        if time.monotonic() >= deadline:
            raise RuntimeError(f"Playground process group {worker.pid} did not stop")
        time.sleep(0.05)
