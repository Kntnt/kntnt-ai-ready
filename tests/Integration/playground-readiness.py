"""Check real HTTP disconnects at the Playground startup boundary.

Run with Python 3. A closing fixture must be retried during startup, while
transport failures in the subsequent verification must still escape. Worker
shutdown must also treat a process group of only zombies as stopped, and every
harness must stop its complete server group on success, failure, SIGINT and
SIGTERM, even when the launcher does not pass a signal on to its child.
"""

from contextlib import redirect_stdout
import errno
from http.client import RemoteDisconnected
from http.server import BaseHTTPRequestHandler, HTTPServer
import importlib.util
import io
import json
import os
from pathlib import Path
import signal
import socket
import subprocess
import sys
import tempfile
import threading
import time
from types import SimpleNamespace
import unittest
from unittest.mock import Mock, patch

import playground_process


# Answer like a ready Playground home page; with FAKE_STALL set, record the PHP
# runtime probe in that file and hold it open, so a harness is mid-request.
FAKE_SERVER = """import os, sys, time
from http.server import BaseHTTPRequestHandler, HTTPServer
class Handler(BaseHTTPRequestHandler):
 def do_GET(self):
  if "php-version" in self.path and os.environ.get("FAKE_STALL"):
   open(os.environ["FAKE_STALL"], "w").close()
   time.sleep(60)
  self.send_response(200)
  self.send_header("Content-Length", "0")
  self.end_headers()
 def log_message(self, *args): pass
HTTPServer(("127.0.0.1", int(sys.argv[1])), Handler).serve_forever()
"""

# Stand in for npm exec: start the listening child and record its PID, but do
# not pass a signal on to it, so stopping only the launcher leaves it serving.
FAKE_NPX = """#!/usr/bin/env bash
for argument in "$@"; do
	[[ "$argument" == --port=* ]] && port="${argument#--port=}"
done
python3 -c "$FAKE_SERVER" "$port" &
echo "$!" >"$FAKE_SERVER_PID"
wait
"""

# An e2e script's shape: own a worker group and stop it in finally.
TERMINATED_RUNNER = """import subprocess, sys, time
sys.path.insert(0, sys.argv[1])
from playground_process import stop_worker
worker = subprocess.Popen([sys.executable, "-c", "import time; time.sleep(60)"], start_new_session=True)
try:
    print(worker.pid, flush=True)
    time.sleep(60)
finally:
    stop_worker(worker)
"""


class ClosingFixture(BaseHTTPRequestHandler):
    """Close the first real connection, then identify the fresh fixture."""

    def do_GET(self):
        """Expose the shutdown/startup race without replacing the HTTP client."""
        self.server.paths.append(self.path)
        if len(self.server.paths) == 1:
            self.close_connection = True
            return
        body = json.dumps({"php": "8.4.20", "sources": [1, 2, 3, 4, 5, 6], "ids": [1]}).encode()
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, format, *args):
        """Keep fixture traffic out of the assertion output."""
        return


class ReadinessTests(unittest.TestCase):
    """Exercise the two failing callers at their actual startup HTTP seam."""

    def exercise(self, filename, port_key, verification_error=False, without_tracker=False):
        """Keep the real request/control functions and isolate worker ownership."""
        path = Path(__file__).with_name(filename)
        spec = importlib.util.spec_from_file_location("readiness_subject", path)
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        server = HTTPServer(("127.0.0.1", 0), ClosingFixture)
        server.paths = []
        thread = threading.Thread(target=server.serve_forever, kwargs={"poll_interval": 0.01})
        thread.start()
        port = server.server_address[1]
        worker = SimpleNamespace(pid=1, poll=lambda: None, wait=lambda timeout: 0)
        verify = Mock(side_effect=RemoteDisconnected("verification disconnect") if verification_error else None)
        stop = Mock()
        environment = {port_key: str(port)}
        owned_os = SimpleNamespace(environ=environment, killpg=Mock())
        command = Mock(side_effect=FileNotFoundError("uv") if without_tracker else None)
        owned_subprocess = SimpleNamespace(Popen=Mock(return_value=worker), run=command, STDOUT=subprocess.STDOUT, DEVNULL=subprocess.DEVNULL, TimeoutExpired=subprocess.TimeoutExpired)
        owned_path = Mock(wraps=Path)
        owned_path.home.return_value = Path("/tmp/kntnt-ai-ready-no-personal-tracker")
        try:
            with patch.object(module, "os", owned_os), patch.object(module, "subprocess", owned_subprocess), patch.object(module, "time", SimpleNamespace(sleep=Mock())), patch.object(module, "tempfile", SimpleNamespace(TemporaryFile=io.BytesIO)), patch.object(module, "verify", verify), patch.object(module, "stop_worker", stop), patch.object(module, "Path", owned_path) if without_tracker else patch.object(module, "Path", Path), redirect_stdout(io.StringIO()):
                if verification_error:
                    with self.assertRaisesRegex(RemoteDisconnected, "verification disconnect"):
                        module.run("/sub")
                else:
                    module.run("/sub")
            self.assertEqual(len(server.paths), 2)
            self.assertTrue(all(path.startswith("/sub/") for path in server.paths))
            verify.assert_called_once_with(f"http://127.0.0.1:{port}/sub")
            stop.assert_called_once()
            self.assertIs(stop.call_args.args[0], worker)
            if without_tracker:
                command.assert_not_called()
        finally:
            server.shutdown()
            server.server_close()
            thread.join()

    def test_missing_personal_tracker_does_not_require_uv(self):
        """A portable runner must boot without the maintainer's private tool."""
        self.exercise("playground-canonical-links.py", "KNTNT_CANONICAL_LINKS_PORT", without_tracker=True)

    def test_server_child_stops_after_launcher_exits(self):
        """A terminated launcher must not leave its listening child alive."""
        spec = importlib.util.spec_from_file_location("owned_worker_subject", Path(__file__).with_name("playground-indirect.py"))
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        with socket.socket() as reservation:
            reservation.bind(("127.0.0.1", 0))
            port = reservation.getsockname()[1]
        child = """import json,signal,sys
from http.server import BaseHTTPRequestHandler,HTTPServer
signal.signal(signal.SIGTERM,signal.SIG_IGN)
class Handler(BaseHTTPRequestHandler):
 def do_GET(self):
  body=json.dumps({"php":"8.4.20"}).encode()
  self.send_response(200)
  self.send_header("Content-Type","application/json")
  self.send_header("Content-Length",str(len(body)))
  self.end_headers()
  self.wfile.write(body)
 def log_message(self,*args): pass
HTTPServer(("127.0.0.1",int(sys.argv[1])),Handler).serve_forever()
"""
        parent = "import subprocess,sys,time; subprocess.Popen([sys.executable,'-c',sys.argv[1],sys.argv[2]]); time.sleep(60)"
        workers = []

        def start_worker(*args, **kwargs):
            """Create the same owned process-group shape as npm and its CLI child."""
            worker = subprocess.Popen([sys.executable, "-c", parent, child, str(port)], **kwargs)
            workers.append(worker)
            tracker = Path.home() / ".agents/skills/kntnt/features/session-cleanup/scripts/session_cleanup.py"
            if tracker.exists():
                subprocess.run(["uv", "run", str(tracker), "add", "pid", str(worker.pid), "Release readiness regression: owned launcher and HTTP child"], check=True, stdout=subprocess.DEVNULL)
            return worker

        verify = Mock()
        owned_subprocess = SimpleNamespace(Popen=start_worker, run=Mock(), STDOUT=subprocess.STDOUT, DEVNULL=subprocess.DEVNULL, TimeoutExpired=subprocess.TimeoutExpired)
        owned_os = SimpleNamespace(environ={"KNTNT_INDIRECT_PORT": str(port)}, killpg=os.killpg)
        try:
            with patch.object(module, "os", owned_os), patch.object(module, "subprocess", owned_subprocess), patch.object(module, "verify", verify), redirect_stdout(io.StringIO()):
                module.run("/sub")
            verify.assert_called_once_with(f"http://127.0.0.1:{port}/sub")
            self.assertIsNotNone(workers[0].returncode)
            with socket.socket() as probe:
                self.assertNotEqual(probe.connect_ex(("127.0.0.1", port)), 0, "The launcher exited but its HTTP child is still listening")
        finally:
            for worker in workers:
                playground_process.signal_group(worker.pid, signal.SIGKILL)
                worker.wait(timeout=5)

    def test_zombie_only_group_counts_as_stopped(self):
        """Darwin answers EPERM for a group of zombies; shutdown must still finish."""
        worker = subprocess.Popen([sys.executable, "-c", "pass"], start_new_session=True)
        try:
            os.waitid(os.P_PID, worker.pid, os.WEXITED | os.WNOWAIT)
            playground_process.stop_worker(worker)
            self.assertEqual(worker.returncode, 0)
        finally:
            worker.wait(timeout=5)

    def test_permission_failure_with_live_member_escapes(self):
        """EPERM while an owned process still runs is a fault, not a stop."""
        worker = subprocess.Popen([sys.executable, "-c", "import time; time.sleep(60)"], start_new_session=True)
        denied = Mock(side_effect=PermissionError(errno.EPERM, "Operation not permitted"))
        try:
            with patch.object(playground_process.os, "killpg", denied), self.assertRaises(PermissionError):
                playground_process.stop_worker(worker)
        finally:
            os.killpg(worker.pid, signal.SIGKILL)
            worker.wait(timeout=5)

    def test_relative_fixture_retries_only_startup_disconnect(self):
        """An EOF from the closing worker must not abort subdirectory startup."""
        self.exercise("playground-relative-references.py", "KNTNT_REFERENCES_PORT")

    def test_indirect_fixture_retries_only_startup_disconnect(self):
        """The second installation must reach its fresh JSON fixture."""
        self.exercise("playground-indirect.py", "KNTNT_INDIRECT_PORT")

    def test_relative_verification_disconnect_escapes(self):
        """After readiness, the same transport error must fail verification."""
        self.exercise("playground-relative-references.py", "KNTNT_REFERENCES_PORT", True)

    def test_indirect_verification_disconnect_escapes(self):
        """Startup retries must not hide a failed artifact probe."""
        self.exercise("playground-indirect.py", "KNTNT_INDIRECT_PORT", True)


def running(pid):
    """Return whether the process exists and has not become a zombie."""
    state = subprocess.run(["ps", "-o", "stat=", "-p", str(pid)], capture_output=True, text=True).stdout.strip()
    return state != "" and not state.startswith("Z")


def listening(port):
    """Return whether anything still accepts connections on the port."""
    with socket.socket() as probe:
        return probe.connect_ex(("127.0.0.1", port)) == 0


def free_port():
    """Reserve an unused local port number for one fake server."""
    with socket.socket() as reservation:
        reservation.bind(("127.0.0.1", 0))
        return reservation.getsockname()[1]


class ShutdownTests(unittest.TestCase):
    """Run the real harness scripts against a launcher that leaks its child."""

    def run_harness(self, script, port_variable, interrupt=None):
        """Stop the harness the given way and assert that its server is gone."""
        directory = Path(__file__).resolve().parent
        port = free_port()
        with tempfile.TemporaryDirectory() as scratch:

            # Put the leaking launcher first in PATH and record its server.
            scratch = Path(scratch)
            launcher = scratch / "npx"
            launcher.write_text(FAKE_NPX)
            launcher.chmod(0o755)
            stall = scratch / "stalled"
            environment = {
                **os.environ,
                "PATH": str(scratch) + os.pathsep + os.environ["PATH"],
                port_variable: str(port),
                "FAKE_SERVER": FAKE_SERVER,
                "FAKE_SERVER_PID": str(scratch / "server.pid"),
            }
            if interrupt:
                environment["FAKE_STALL"] = str(stall)

            # Run the harness in its own group, as a terminal's foreground job.
            harness = subprocess.Popen(["bash", str(directory / script)], env=environment, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
            server = None
            try:
                if interrupt:
                    deadline = time.monotonic() + 30
                    while not stall.exists():
                        self.assertLess(time.monotonic(), deadline, "the harness never probed its server")
                        time.sleep(0.1)
                    signal_number, target = interrupt
                    (os.killpg if target == "group" else os.kill)(harness.pid, signal_number)
                status = harness.wait(timeout=60)
                server = int((scratch / "server.pid").read_text())

                # The harness must fail or die of the signal, never pass.
                self.assertNotEqual(status, 0)
                self.assertFalse(running(server), f"{script} left its server process {server} running")
                self.assertFalse(listening(port), f"{script} left port {port} listening")
            finally:
                if harness.poll() is None:
                    os.killpg(harness.pid, signal.SIGKILL)
                    harness.wait(timeout=5)
                if server and running(server):
                    os.kill(server, signal.SIGKILL)

    def test_e2e_stops_its_server_when_it_fails(self):
        """A failed root run must not leave the server that the next run reuses."""
        self.run_harness("playground-e2e.sh", "KNTNT_E2E_PORT")

    def test_e2e_stops_its_server_on_terminal_interrupt(self):
        """Ctrl-C reaches the script's group, not the server's own group."""
        self.run_harness("playground-e2e.sh", "KNTNT_E2E_PORT", (signal.SIGINT, "group"))

    def test_e2e_stops_its_server_on_sigterm(self):
        """kill of the script alone must still stop the whole server group."""
        self.run_harness("playground-e2e.sh", "KNTNT_E2E_PORT", (signal.SIGTERM, "pid"))

    def test_subdirectory_e2e_stops_its_server_when_it_fails(self):
        """The subdirectory run owns a second server on its own port."""
        self.run_harness("playground-e2e-subdir.sh", "KNTNT_E2E_SUBDIR_PORT")

    def test_subdirectory_e2e_stops_its_server_on_terminal_interrupt(self):
        """Ctrl-C during the subdirectory run stops its server too."""
        self.run_harness("playground-e2e-subdir.sh", "KNTNT_E2E_SUBDIR_PORT", (signal.SIGINT, "group"))

    def test_subdirectory_e2e_stops_its_server_on_sigterm(self):
        """SIGTERM during the subdirectory run stops its server too."""
        self.run_harness("playground-e2e-subdir.sh", "KNTNT_E2E_SUBDIR_PORT", (signal.SIGTERM, "pid"))

    def test_audit_stops_its_server_when_it_fails(self):
        """The audit runs twice on one port, so its server must be gone at exit."""
        self.run_harness("playground-audit.sh", "KNTNT_AUDIT_PORT")

    def test_audit_stops_its_server_on_sigterm(self):
        """SIGTERM during the audit stops its server group."""
        self.run_harness("playground-audit.sh", "KNTNT_AUDIT_PORT", (signal.SIGTERM, "pid"))

    def test_server_that_ignores_sigterm_is_killed(self):
        """The stop escalates to SIGKILL rather than return with a live server."""
        helper = Path(__file__).resolve().with_name("playground-server.sh")
        server = "import signal, time; signal.signal(signal.SIGTERM, signal.SIG_IGN); time.sleep(60)"
        command = 'source "$1"; start_playground_server /dev/null python3 -c "$2"; echo "$PLAYGROUND_SERVER_PID"; sleep 1; stop_playground_server 1'
        result = subprocess.run(["bash", "-c", command, "bash", str(helper), server], capture_output=True, text=True, timeout=30)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertFalse(playground_process.has_live_member(int(result.stdout.split()[0])))

    def test_terminated_python_harness_stops_its_worker(self):
        """SIGTERM must run the finally that stops the worker's own session."""
        runner = subprocess.Popen([sys.executable, "-c", TERMINATED_RUNNER, str(Path(__file__).resolve().parent)], stdout=subprocess.PIPE, text=True)
        worker = int(runner.stdout.readline())
        try:
            runner.terminate()
            runner.wait(timeout=15)
            self.assertFalse(playground_process.has_live_member(worker), "SIGTERM left the worker group running")
        finally:
            playground_process.signal_group(worker, signal.SIGKILL)
            runner.stdout.close()


if __name__ == "__main__":
    unittest.main()
