"""
CodeSync — Server Control Panel (NT533)
Giao diện Desktop giúp Bật/Tắt nhanh PHP Web Server (:8000), Node.js WebSocket Relay (:8765),
Unified Reverse Proxy nội bộ & Serveo Tunnel (HTTPS/WSS) cho chế độ cộng tác khác mạng,
theo dõi trạng thái MySQL (:3306), copy link LAN/Internet, tạo SSH Key giữ link >10 phút,
chạy unit/integration test và xem log trực tiếp.
Chỉ sử dụng thư viện chuẩn Python (100% stdlib, không cần cài thêm package).
"""

import atexit
from datetime import datetime
import glob
import ipaddress
import json
import os
import queue
import re
import shutil
import socket
import subprocess
import threading
import time
import tkinter as tk
from tkinter import messagebox, scrolledtext, ttk
import urllib.error
import urllib.parse
import urllib.request
import webbrowser


PROJECT_ROOT = os.path.dirname(os.path.abspath(__file__))
RELAY_DIR = os.path.join(PROJECT_ROOT, "realtime-relay")
PUBLIC_DIR = os.path.join(PROJECT_ROOT, "public")
ROUTER_FILE = os.path.join(PUBLIC_DIR, "router.php")

MYSQL_PORT = 3306
PHP_PORT = 8000
RELAY_PORT = 8765
PROXY_DEFAULT_PORT = 8080

SERVEO_KEYS_URL = "https://console.serveo.net/ssh/keys"
PROVIDER_PINGGY = "pinggy"
PROVIDER_SERVEO = "serveo"
PROVIDER_LABELS = {
    PROVIDER_PINGGY: "Pinggy (60p • Port 443)",
    PROVIDER_SERVEO: "Serveo (SSH Key • Không giới hạn)",
}
ANSI_ESCAPE_RE = re.compile(r"\x1b\[[0-9;?]*[a-zA-Z]")
SERVEO_URL_RE = re.compile(r"Forwarding HTTP traffic from\s+(https://[^\s]+)", re.IGNORECASE)
PINGGY_URL_RE = re.compile(
    r"(https://[a-z0-9-]+\.(?:free\.pinggy\.net|a\.free\.pinggy\.link|run\.pinggy-free\.link))",
    re.IGNORECASE,
)
SUBDOMAIN_RE = re.compile(r"^[a-z0-9][a-z0-9-]{1,30}[a-z0-9]$")

LOCAL_PROXY_JS = r"""
'use strict';
const http = require('http');
const net = require('net');
const LISTEN_PORT = parseInt(process.env.CODESYNC_PROXY_PORT || '8080', 10);
const PHP_PORT = parseInt(process.env.CODESYNC_PHP_PORT || '8000', 10);
const RELAY_PORT = parseInt(process.env.CODESYNC_RELAY_PORT || '8765', 10);

const server = http.createServer((req, res) => {
  const url = req.url || '/';
  const targetPort = (url.startsWith('/health') || url.startsWith('/ws')) ? RELAY_PORT : PHP_PORT;
  const headers = { ...req.headers };
  if (!headers['x-forwarded-proto']) {
    headers['x-forwarded-proto'] = 'https';
  }
  const proxyReq = http.request({
    hostname: '127.0.0.1',
    port: targetPort,
    path: url,
    method: req.method,
    headers,
  }, (proxyRes) => {
    res.writeHead(proxyRes.statusCode || 502, proxyRes.headers);
    proxyRes.pipe(res);
  });
  proxyReq.on('error', (err) => {
    if (!res.headersSent) {
      res.writeHead(502, { 'Content-Type': 'text/plain; charset=utf-8' });
    }
    res.end('Proxy error: ' + err.message);
  });
  req.pipe(proxyReq);
});

server.on('upgrade', (req, clientSocket, head) => {
  const backendSocket = net.connect(RELAY_PORT, '127.0.0.1', () => {
    let raw = `${req.method} ${req.url} HTTP/${req.httpVersion}\r\n`;
    for (let i = 0; i < req.rawHeaders.length; i += 2) {
      raw += `${req.rawHeaders[i]}: ${req.rawHeaders[i + 1]}\r\n`;
    }
    raw += '\r\n';
    backendSocket.write(raw);
    if (head && head.length > 0) {
      backendSocket.write(head);
    }
    backendSocket.pipe(clientSocket);
    clientSocket.pipe(backendSocket);
  });
  const cleanup = () => {
    clientSocket.destroy();
    backendSocket.destroy();
  };
  backendSocket.on('error', cleanup);
  clientSocket.on('error', cleanup);
});

server.listen(LISTEN_PORT, '127.0.0.1', () => {
  console.log(`CodeSync Unified Local Proxy listening on http://127.0.0.1:${LISTEN_PORT} (PHP:${PHP_PORT}, RELAY:${RELAY_PORT})`);
});
"""

CREATE_NO_WINDOW = getattr(subprocess, "CREATE_NO_WINDOW", 0)
MAX_LOG_LINES = 1500

# Bảng màu Dark Slate hiện đại
COLORS = {
    "bg": "#0f172a",
    "surface": "#1e293b",
    "surface_alt": "#162032",
    "border": "#334155",
    "text": "#f8fafc",
    "muted": "#94a3b8",
    "green": "#10b981",
    "green_hover": "#059669",
    "red": "#ef4444",
    "red_hover": "#dc2626",
    "amber": "#f59e0b",
    "sky": "#38bdf8",
    "sky_hover": "#0284c7",
    "violet": "#8b5cf6",
    "violet_hover": "#7c3aed",
    "btn_gray": "#334155",
    "btn_gray_hover": "#475569",
    "log_bg": "#0b1120",
}


def resolve_php_executable():
    """Tìm php.exe theo đúng thứ tự ưu tiên của start_dev.ps1."""
    php_in_path = shutil.which("php")
    if php_in_path and os.path.isfile(php_in_path):
        return php_in_path

    xampp_php = r"C:\xampp\php\php.exe"
    if os.path.isfile(xampp_php):
        return xampp_php

    for pattern in (r"C:\wamp64\bin\php\php*", r"C:\laragon\bin\php\php*"):
        dirs = sorted(glob.glob(pattern), reverse=True)
        for directory in dirs:
            candidate = os.path.join(directory, "php.exe")
            if os.path.isfile(candidate):
                return candidate

    return None


def resolve_node_executable():
    """Tìm node.exe trong PATH."""
    node_exe = shutil.which("node")
    if node_exe and os.path.isfile(node_exe):
        return node_exe
    return None


def resolve_ssh_executable():
    """Tìm ssh.exe trong PATH hoặc thư mục OpenSSH mặc định của Windows."""
    ssh_exe = shutil.which("ssh")
    if ssh_exe and os.path.isfile(ssh_exe):
        return ssh_exe
    win_ssh = r"C:\Windows\System32\OpenSSH\ssh.exe"
    if os.path.isfile(win_ssh):
        return win_ssh
    return None


def resolve_ssh_keygen_executable():
    """Tìm ssh-keygen.exe trong PATH hoặc thư mục OpenSSH mặc định của Windows."""
    keygen_exe = shutil.which("ssh-keygen")
    if keygen_exe and os.path.isfile(keygen_exe):
        return keygen_exe
    win_keygen = r"C:\Windows\System32\OpenSSH\ssh-keygen.exe"
    if os.path.isfile(win_keygen):
        return win_keygen
    return None


def choose_proxy_port(preferred=PROXY_DEFAULT_PORT):
    """Chọn cổng trống cho local reverse proxy (ưu tiên 8080)."""
    if not is_port_open("127.0.0.1", preferred):
        return preferred
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


def validate_subdomain(raw):
    """Kiểm tra subdomain tùy chọn cho Serveo (trống = ngẫu nhiên)."""
    cleaned = (raw or "").strip().lower()
    if not cleaned:
        return True, ""
    if not SUBDOMAIN_RE.match(cleaned):
        return (
            False,
            "Subdomain không hợp lệ. Chỉ dùng chữ thường (a-z), số (0-9) và dấu gạch ngang '-', độ dài 3–32 ký tự, không bắt đầu/kết thúc bằng '-'.",
        )
    return True, cleaned


def find_existing_ssh_pubkey():
    """Tìm SSH public key có sẵn trong ~/.ssh."""
    ssh_dir = os.path.join(os.path.expanduser("~"), ".ssh")
    for name in ("id_ed25519.pub", "id_rsa.pub", "id_ecdsa.pub"):
        candidate = os.path.join(ssh_dir, name)
        if os.path.isfile(candidate):
            return candidate
    return None


def ensure_ssh_public_key():
    """Trả về SSH public key có sẵn hoặc tự tạo cặp id_ed25519 mới (không ghi đè khóa cũ)."""
    existing = find_existing_ssh_pubkey()
    if existing:
        try:
            with open(existing, "r", encoding="utf-8") as f:
                key_text = f.read().strip()
            if key_text:
                return True, existing, key_text, False
        except OSError as exc:
            return False, existing, f"Không thể đọc SSH key tại {existing}: {exc}", False

    keygen_exe = resolve_ssh_keygen_executable()
    if not keygen_exe:
        return False, None, "Không tìm thấy ssh-keygen.exe trên máy.", False

    ssh_dir = os.path.join(os.path.expanduser("~"), ".ssh")
    try:
        os.makedirs(ssh_dir, exist_ok=True)
    except OSError as exc:
        return False, None, f"Không thể tạo thư mục {ssh_dir}: {exc}", False

    priv_path = os.path.join(ssh_dir, "id_ed25519")
    pub_path = priv_path + ".pub"
    if os.path.exists(priv_path) and not os.path.exists(pub_path):
        return False, priv_path, f"Đã tồn tại {priv_path} nhưng thiếu file .pub. Vui lòng kiểm tra thủ công.", False

    try:
        result = subprocess.run(
            [keygen_exe, "-t", "ed25519", "-N", "", "-f", priv_path, "-C", "codesync-serveo"],
            capture_output=True,
            text=True,
            encoding="utf-8",
            errors="replace",
            creationflags=CREATE_NO_WINDOW,
            timeout=15,
        )
        if result.returncode != 0:
            err = (result.stderr or result.stdout or "").strip()
            return False, None, f"ssh-keygen thất bại (mã {result.returncode}): {err}", False
        with open(pub_path, "r", encoding="utf-8") as f:
            key_text = f.read().strip()
        return True, pub_path, key_text, True
    except Exception as exc:
        return False, None, f"Lỗi khi tạo SSH key: {exc}", False


def is_port_open(host, port, timeout=0.4):
    """Kiểm tra nhanh cổng TCP có đang lắng nghe không."""
    sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    sock.settimeout(timeout)
    try:
        return sock.connect_ex((host, port)) == 0
    except OSError:
        return False
    finally:
        sock.close()


def fetch_relay_health(timeout=0.6):
    """Gọi GET /health của Node Relay Server để lấy thông tin phòng và kết nối."""
    url = f"http://127.0.0.1:{RELAY_PORT}/health"
    try:
        req = urllib.request.Request(url, method="GET")
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            if resp.status != 200:
                return None
            payload = resp.read().decode("utf-8", errors="replace")
            data = json.loads(payload)
            return data if isinstance(data, dict) else None
    except (urllib.error.URLError, TimeoutError, json.JSONDecodeError, OSError):
        return None


def _is_valid_lan_ip(ip_str):
    """Loại trừ loopback và link-local APIPA (169.254.x.x)."""
    try:
        addr = ipaddress.IPv4Address(ip_str)
    except ValueError:
        return False
    return not (addr.is_loopback or addr.is_link_local or addr.is_unspecified)


def _ip_priority_key(ip_str, primary_ip):
    """Ưu tiên IP outbound chính, sau đó đến IP LAN thật (tránh đuôi .0/.1 của card ảo)."""
    is_primary = 0 if ip_str == primary_ip else 1
    try:
        addr = ipaddress.IPv4Address(ip_str)
        is_private = 0 if addr.is_private else 1
    except ValueError:
        is_private = 2
    last_octet = ip_str.split(".")[-1]
    is_virtual_octet = 1 if last_octet in ("0", "1") else 0
    return (is_primary, is_private, is_virtual_octet, ip_str)


def get_lan_ipv4_addresses():
    """Trả về danh sách IPv4 LAN khả dụng (ưu tiên Wi-Fi/Hotspot thật lên đầu)."""
    primary_ip = None
    sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    try:
        sock.settimeout(0.3)
        sock.connect(("8.8.8.8", 80))
        candidate = sock.getsockname()[0]
        if _is_valid_lan_ip(candidate):
            primary_ip = candidate
    except OSError:
        pass
    finally:
        sock.close()

    candidates = set()
    if primary_ip:
        candidates.add(primary_ip)

    try:
        infos = socket.getaddrinfo(socket.gethostname(), None, socket.AF_INET)
        for info in infos:
            ip_str = info[4][0]
            if _is_valid_lan_ip(ip_str):
                candidates.add(ip_str)
    except OSError:
        pass

    if not candidates:
        return ["127.0.0.1"]

    return sorted(candidates, key=lambda ip: _ip_priority_key(ip, primary_ip))


class ServerManager:
    """Quản lý vòng đời tiến trình con PHP Web Server, Node Relay, Local Proxy, Serveo Tunnel và chạy test."""

    def __init__(self, log_cb):
        self.log_cb = log_cb
        self.lock = threading.Lock()
        self.php_proc = None
        self.relay_proc = None
        self.proxy_proc = None
        self.tunnel_proc = None
        self.test_proc = None
        self._stopping = False
        self._replacing_tunnel = False

        self.internet_mode = False
        self.tunnel_provider = PROVIDER_PINGGY
        self.public_url = None
        self.public_ws_url = None
        self.proxy_port = None
        self.tunnel_subdomain = ""
        self.tunnel_expired = False

        self._tunnel_url_event = threading.Event()
        self._tunnel_detected_url = None
        self._tunnel_last_error = ""

    def is_managed_running(self):
        """Trả về (php_alive, relay_alive) đối với tiến trình do GUI này khởi chạy."""
        with self.lock:
            php_alive = self.php_proc is not None and self.php_proc.poll() is None
            relay_alive = self.relay_proc is not None and self.relay_proc.poll() is None
        return php_alive, relay_alive

    def get_managed_pids(self):
        """Trả về (php_pid, relay_pid) hoặc None nếu chưa chạy."""
        with self.lock:
            php_pid = self.php_proc.pid if (self.php_proc and self.php_proc.poll() is None) else None
            relay_pid = self.relay_proc.pid if (self.relay_proc and self.relay_proc.poll() is None) else None
        return php_pid, relay_pid

    def get_tunnel_state(self):
        """Trả về snapshot trạng thái chế độ Internet / Serveo tunnel."""
        with self.lock:
            proxy_alive = self.proxy_proc is not None and self.proxy_proc.poll() is None
            tunnel_alive = self.tunnel_proc is not None and self.tunnel_proc.poll() is None
            return {
                "internet_mode": self.internet_mode,
                "provider": self.tunnel_provider,
                "proxy_alive": proxy_alive,
                "tunnel_alive": tunnel_alive,
                "public_url": self.public_url,
                "public_ws_url": self.public_ws_url,
                "proxy_port": self.proxy_port,
                "tunnel_expired": self.tunnel_expired,
                "has_ssh_key": find_existing_ssh_pubkey() is not None,
            }

    def _spawn_process(self, cmd, cwd, extra_env=None):
        env = os.environ.copy()
        env["PYTHONIOENCODING"] = "utf-8"
        if extra_env:
            for key, val in extra_env.items():
                if val is not None:
                    env[str(key)] = str(val)
        return subprocess.Popen(
            cmd,
            cwd=cwd,
            stdout=subprocess.PIPE,
            stderr=subprocess.STDOUT,
            stdin=subprocess.DEVNULL,
            text=True,
            encoding="utf-8",
            errors="replace",
            bufsize=1,
            env=env,
            creationflags=CREATE_NO_WINDOW,
        )

    def _stream_output(self, proc, tag, on_unexpected_exit=None):
        """Đọc stdout/stderr của tiến trình con theo từng dòng không làm treo GUI."""
        try:
            if proc.stdout is not None:
                for raw_line in proc.stdout:
                    line = raw_line.rstrip("\r\n")
                    if not line:
                        continue
                    out_tag = tag
                    if tag == "PHP" and "php_xdebug" in line and "Failed loading" in line:
                        out_tag = "WARN"
                    self.log_cb(out_tag, line)
        except Exception as exc:
            self.log_cb("WARN", f"[{tag}] Lỗi đọc luồng log: {exc}")
        finally:
            code = proc.poll()
            if (
                on_unexpected_exit
                and not self._stopping
                and code is not None
                and not (tag == "PHP" and self._replacing_tunnel)
            ):
                on_unexpected_exit(tag, code)

    def _stream_tunnel_output(self, proc, provider):
        """Đọc log từ Pinggy/Serveo SSH tunnel, tách URL HTTPS công khai và phát hiện hết hạn."""
        saw_expiry = False
        url_re = PINGGY_URL_RE if provider == PROVIDER_PINGGY else SERVEO_URL_RE
        provider_name = "Pinggy" if provider == PROVIDER_PINGGY else "Serveo"
        try:
            if proc.stdout is not None:
                for raw_line in proc.stdout:
                    cleaned = ANSI_ESCAPE_RE.sub("", raw_line).rstrip("\r\n").strip()
                    if not cleaned:
                        continue

                    match = url_re.search(cleaned)
                    if match:
                        found_url = match.group(1).rstrip("/")
                        with self.lock:
                            if not self._tunnel_url_event.is_set():
                                self._tunnel_detected_url = found_url
                                self._tunnel_url_event.set()
                        self.log_cb("TUNNEL", cleaned)
                        continue

                    lower = cleaned.lower()
                    is_expired_msg = (
                        "expired:" in lower
                        or "has expired" in lower
                        or "tunnel expired" in lower
                        or "anonymous tunnels last" in lower
                    )
                    if is_expired_msg:
                        saw_expiry = True
                        with self.lock:
                            if proc is self.tunnel_proc:
                                self.tunnel_expired = True
                            self._tunnel_last_error = cleaned
                        self.log_cb("WARN", cleaned)
                        continue

                    if (
                        "error" in lower
                        or "failed" in lower
                        or "denied" in lower
                        or "refused" in lower
                        or "cannot" in lower
                        or "already" in lower
                    ):
                        with self.lock:
                            self._tunnel_last_error = cleaned

                    self.log_cb("TUNNEL", cleaned)
        except Exception as exc:
            self.log_cb("WARN", f"[TUNNEL] Lỗi đọc luồng log: {exc}")
        finally:
            code = proc.poll()
            with self.lock:
                is_current = proc is self.tunnel_proc
                stopping = self._stopping or self._replacing_tunnel
                if is_current and not stopping:
                    self.tunnel_expired = True
            if is_current and not stopping and code is not None:
                if saw_expiry:
                    if provider == PROVIDER_PINGGY:
                        self.log_cb(
                            "WARN",
                            "Link Pinggy miễn phí (60 phút) đã hết hạn. Nhấn [↻ Đổi link] để lấy link mới ngay.",
                        )
                    else:
                        self.log_cb(
                            "WARN",
                            "Link Serveo tạm (ẩn danh) đã hết hạn 10 phút. Nhấn [↻ Đổi link] để lấy link mới hoặc bấm [🔑 SSH Key (Serveo)] để gỡ giới hạn thời gian.",
                        )
                else:
                    self.log_cb(
                        "WARN",
                        f"{provider_name} tunnel đã ngắt (exit code {code}). Nhấn [↻ Đổi link] để kết nối lại.",
                    )

    def _on_child_exit(self, tag, exit_code):
        if self._stopping:
            return
        level = "SYS" if exit_code == 0 else "ERR"
        self.log_cb(level, f"{tag} đã thoát (exit code {exit_code}).")

    def _start_proxy_proc(self, node_exe, proxy_port):
        proxy_env = {
            "CODESYNC_PROXY_PORT": str(proxy_port),
            "CODESYNC_PHP_PORT": str(PHP_PORT),
            "CODESYNC_RELAY_PORT": str(RELAY_PORT),
        }
        proxy_proc = self._spawn_process([node_exe, "-e", LOCAL_PROXY_JS], PROJECT_ROOT, extra_env=proxy_env)
        threading.Thread(
            target=self._stream_output,
            args=(proxy_proc, "PROXY", self._on_child_exit),
            daemon=True,
        ).start()

        deadline = time.time() + 3.0
        while time.time() < deadline:
            if proxy_proc.poll() is not None:
                return False, proxy_proc, f"Local Reverse Proxy thoát sớm (exit code {proxy_proc.poll()})."
            if is_port_open("127.0.0.1", proxy_port, timeout=0.25):
                return True, proxy_proc, ""
            time.sleep(0.15)
        return False, proxy_proc, f"Local Reverse Proxy không mở được cổng nội bộ {proxy_port}."

    def _start_tunnel(self, ssh_exe, proxy_port, provider, clean_sub):
        with self.lock:
            self._tunnel_detected_url = None
            self._tunnel_last_error = ""
        self._tunnel_url_event.clear()

        if provider == PROVIDER_PINGGY:
            if find_existing_ssh_pubkey() is None:
                ok_key, key_path, key_or_err, _created = ensure_ssh_public_key()
                if not ok_key:
                    return False, None, None, f"Không thể tạo SSH key cho Pinggy (BatchMode): {key_or_err}"
                self.log_cb("SYS", f"Đã tự tạo SSH key cho Pinggy: {key_path}")
            ssh_cmd = [
                ssh_exe,
                "-4",
                "-T",
                "-p",
                "443",
                "-o",
                "StrictHostKeyChecking=no",
                "-o",
                "UserKnownHostsFile=NUL",
                "-o",
                "BatchMode=yes",
                "-o",
                "ConnectTimeout=10",
                "-o",
                "ServerAliveInterval=30",
                "-o",
                "ServerAliveCountMax=3",
                "-o",
                "ExitOnForwardFailure=yes",
                f"-R0:127.0.0.1:{proxy_port}",
                "a.pinggy.io",
            ]
            self.log_cb("TUNNEL", f"Đang mở Pinggy SSH tunnel (port 443 -> 127.0.0.1:{proxy_port})...")
            provider_name = "Pinggy"
        else:
            forward_spec = f"{clean_sub}:80:127.0.0.1:{proxy_port}" if clean_sub else f"80:127.0.0.1:{proxy_port}"
            ssh_cmd = [
                ssh_exe,
                "-4",
                "-T",
                "-o",
                "StrictHostKeyChecking=no",
                "-o",
                "UserKnownHostsFile=NUL",
                "-o",
                "ConnectTimeout=10",
                "-o",
                "ServerAliveInterval=30",
                "-o",
                "ServerAliveCountMax=3",
                "-o",
                "ExitOnForwardFailure=yes",
                "-R",
                forward_spec,
                "serveo.net",
            ]
            self.log_cb("TUNNEL", f"Đang mở Serveo SSH tunnel ({forward_spec})...")
            provider_name = "Serveo"

        try:
            tunnel_proc = self._spawn_process(ssh_cmd, PROJECT_ROOT)
        except Exception as exc:
            return False, None, None, f"Không thể khởi chạy ssh.exe: {exc}"

        with self.lock:
            self.tunnel_proc = tunnel_proc

        threading.Thread(
            target=self._stream_tunnel_output,
            args=(tunnel_proc, provider),
            daemon=True,
        ).start()

        deadline = time.time() + 18.0
        while time.time() < deadline:
            if self._tunnel_url_event.is_set():
                with self.lock:
                    public_url = self._tunnel_detected_url
                if public_url:
                    parsed = urllib.parse.urlparse(public_url)
                    public_ws_url = f"wss://{parsed.netloc}/ws"
                    return True, tunnel_proc, public_url, public_ws_url
            if tunnel_proc.poll() is not None:
                with self.lock:
                    err_hint = self._tunnel_last_error
                detail = f" ({err_hint})" if err_hint else ""
                return False, tunnel_proc, None, f"{provider_name} SSH đóng kết nối sớm (mã {tunnel_proc.poll()}){detail}."
            time.sleep(0.2)

        return (
            False,
            tunnel_proc,
            None,
            f"Quá 18 giây nhưng chưa nhận được URL HTTPS từ {provider_name}. Hãy kiểm tra mạng hoặc đổi nhà cung cấp tunnel.",
        )

    def _ensure_node_modules(self):
        node_modules_dir = os.path.join(RELAY_DIR, "node_modules")
        if os.path.isdir(node_modules_dir):
            return True, ""

        npm_cmd = shutil.which("npm.cmd") or shutil.which("npm")
        if not npm_cmd:
            return False, "Thiếu realtime-relay/node_modules và không tìm thấy npm để cài đặt."

        self.log_cb("SYS", "Chưa thấy node_modules trong realtime-relay/. Đang chạy npm install...")
        try:
            proc = self._spawn_process([npm_cmd, "install", "--no-audit", "--no-fund"], RELAY_DIR)
            for raw_line in proc.stdout:
                line = raw_line.rstrip("\r\n")
                if line:
                    self.log_cb("SYS", f"[npm] {line}")
            code = proc.wait()
            if code != 0:
                return False, f"npm install thất bại với mã lỗi {code}."
            return True, ""
        except Exception as exc:
            return False, f"Lỗi khi chạy npm install: {exc}"

    def start(self, enable_internet=False, subdomain="", provider=PROVIDER_PINGGY):
        """Khởi động Node Relay (:8765), tùy chọn Proxy + Tunnel (Pinggy/Serveo), và PHP Web Server (:8000)."""
        if provider not in (PROVIDER_PINGGY, PROVIDER_SERVEO):
            provider = PROVIDER_PINGGY

        with self.lock:
            any_alive = any(
                proc is not None and proc.poll() is None
                for proc in (self.php_proc, self.relay_proc, self.proxy_proc, self.tunnel_proc)
            )
            if any_alive:
                return False, "Server đang chạy sẵn rồi."

            if is_port_open("127.0.0.1", PHP_PORT):
                msg = f"Cổng {PHP_PORT} đang bị một tiến trình khác chiếm dụng. Hãy tắt tiến trình cũ trước."
                self.log_cb("WARN", msg)
                return False, msg

            if is_port_open("127.0.0.1", RELAY_PORT):
                msg = f"Cổng {RELAY_PORT} đang bị một tiến trình khác chiếm dụng. Hãy tắt tiến trình cũ trước."
                self.log_cb("WARN", msg)
                return False, msg

            php_exe = resolve_php_executable()
            if not php_exe:
                msg = "Không tìm thấy php.exe trong PATH, XAMPP, WAMP hoặc Laragon."
                self.log_cb("ERR", msg)
                return False, msg

            node_exe = resolve_node_executable()
            if not node_exe:
                msg = "Không tìm thấy Node.js (node.exe) trong PATH."
                self.log_cb("ERR", msg)
                return False, msg

            if not os.path.isfile(ROUTER_FILE):
                msg = f"Không tìm thấy router PHP tại: {ROUTER_FILE}"
                self.log_cb("ERR", msg)
                return False, msg

            ssh_exe = None
            clean_sub = ""
            if enable_internet:
                ssh_exe = resolve_ssh_executable()
                if not ssh_exe:
                    msg = "Không tìm thấy OpenSSH (ssh.exe) để bật chế độ Internet."
                    self.log_cb("ERR", msg)
                    return False, msg
                if provider == PROVIDER_SERVEO:
                    ok_sub, sub_or_err = validate_subdomain(subdomain)
                    if not ok_sub:
                        self.log_cb("WARN", sub_or_err)
                        return False, sub_or_err
                    clean_sub = sub_or_err

            self._stopping = False
            self._replacing_tunnel = False
            self.tunnel_expired = False

        ok_deps, deps_err = self._ensure_node_modules()
        if not ok_deps:
            self.log_cb("ERR", deps_err)
            return False, deps_err

        if not is_port_open("127.0.0.1", MYSQL_PORT):
            self.log_cb(
                "WARN",
                "MySQL (:3306) hiện chưa bật! Hãy mở WAMP/XAMPP và Start MySQL để đăng nhập/lưu phòng.",
            )

        provider_name = "Pinggy" if provider == PROVIDER_PINGGY else "Serveo"
        mode_label = f"Internet ({provider_name} HTTPS/WSS) + LAN" if enable_internet else "Nội bộ / LAN"
        self.log_cb("SYS", f"Đang khởi động CodeSync ở chế độ: {mode_label}...")
        self.log_cb("SYS", f"PHP sử dụng: {php_exe}")

        try:
            relay_proc = self._spawn_process([node_exe, "server.js"], RELAY_DIR)
        except Exception as exc:
            self.log_cb("ERR", f"Không thể khởi chạy Node Relay: {exc}")
            return False, str(exc)

        with self.lock:
            self.relay_proc = relay_proc

        threading.Thread(
            target=self._stream_output,
            args=(relay_proc, "RELAY", self._on_child_exit),
            daemon=True,
        ).start()

        public_url = None
        public_ws_url = None
        proxy_port = None
        proxy_proc = None
        tunnel_proc = None

        if enable_internet:
            proxy_port = choose_proxy_port()
            self.log_cb("PROXY", f"Khởi động Unified Reverse Proxy tại http://127.0.0.1:{proxy_port}...")
            try:
                ok_proxy, proxy_proc, proxy_err = self._start_proxy_proc(node_exe, proxy_port)
            except Exception as exc:
                self.stop()
                msg = f"Không thể khởi chạy Local Reverse Proxy: {exc}"
                self.log_cb("ERR", msg)
                return False, msg
            with self.lock:
                self.proxy_proc = proxy_proc
            if not ok_proxy:
                self.stop()
                self.log_cb("ERR", proxy_err)
                return False, proxy_err

            ok_tunnel, tunnel_proc, public_url, ws_or_err = self._start_tunnel(
                ssh_exe, proxy_port, provider, clean_sub
            )
            if not ok_tunnel:
                self.stop()
                self.log_cb("ERR", ws_or_err)
                return False, ws_or_err
            public_ws_url = ws_or_err

        php_cmd = [php_exe, "-S", f"0.0.0.0:{PHP_PORT}", "-t", PUBLIC_DIR, ROUTER_FILE]
        php_env = {"RELAY_WS_URL": public_ws_url} if enable_internet else None
        try:
            php_proc = self._spawn_process(php_cmd, PROJECT_ROOT, extra_env=php_env)
        except Exception as exc:
            self.stop()
            self.log_cb("ERR", f"Không thể khởi chạy PHP Web Server: {exc}")
            return False, str(exc)

        with self.lock:
            self.php_proc = php_proc

        threading.Thread(
            target=self._stream_output,
            args=(php_proc, "PHP", self._on_child_exit),
            daemon=True,
        ).start()

        # Chờ ngắn để xác nhận toàn bộ tiến trình sống ổn định
        time.sleep(0.65)
        checks = [relay_proc, php_proc]
        if enable_internet:
            checks.extend([proxy_proc, tunnel_proc])
        if any(proc is None or proc.poll() is not None for proc in checks):
            self.stop()
            msg = "Một trong các thành phần server đã tắt ngay khi vừa khởi động. Xem chi tiết ở khung Log."
            self.log_cb("ERR", msg)
            return False, msg

        with self.lock:
            self.internet_mode = enable_internet
            self.tunnel_provider = provider
            self.public_url = public_url
            self.public_ws_url = public_ws_url
            self.proxy_port = proxy_port
            self.tunnel_subdomain = clean_sub
            self.tunnel_expired = False

        if enable_internet:
            self.log_cb("SYS", f"Server đã sẵn sàng! Public HTTPS ({provider_name}): {public_url}")
            self.log_cb("SYS", f"WebSocket WSS Relay: {public_ws_url}")
        else:
            self.log_cb(
                "SYS",
                f"Server đã sẵn sàng! Local: http://127.0.0.1:{PHP_PORT} | Relay: ws://0.0.0.0:{RELAY_PORT}/ws",
            )
        return True, ""

    def reconnect_tunnel(self, subdomain="", provider=None):
        """Kết nối lại tunnel (Pinggy/Serveo) và khởi động lại PHP với RELAY_WS_URL mới."""
        with self.lock:
            if not self.internet_mode:
                return False, "Server hiện không chạy ở chế độ Internet."
            if not self.relay_proc or self.relay_proc.poll() is not None:
                return False, "Node.js Relay chưa chạy. Hãy nhấn [▶ Bật Server] lại."
            active_provider = provider if provider in (PROVIDER_PINGGY, PROVIDER_SERVEO) else self.tunnel_provider
            old_tunnel = self.tunnel_proc
            old_php = self.php_proc
            proxy_alive = self.proxy_proc is not None and self.proxy_proc.poll() is None
            proxy_port = self.proxy_port
            self.tunnel_proc = None
            self.php_proc = None
            self._replacing_tunnel = True

        clean_sub = ""
        if active_provider == PROVIDER_SERVEO:
            ok_sub, sub_or_err = validate_subdomain(subdomain)
            if not ok_sub:
                with self.lock:
                    self._replacing_tunnel = False
                    self.tunnel_proc = old_tunnel
                    self.php_proc = old_php
                self.log_cb("WARN", sub_or_err)
                return False, sub_or_err
            clean_sub = sub_or_err

        ssh_exe = resolve_ssh_executable()
        php_exe = resolve_php_executable()
        node_exe = resolve_node_executable()
        provider_name = "Pinggy" if active_provider == PROVIDER_PINGGY else "Serveo"
        if not ssh_exe or not php_exe or not node_exe:
            with self.lock:
                self._replacing_tunnel = False
            msg = f"Thiếu ssh.exe, php.exe hoặc node.exe khi đổi link {provider_name}."
            self.log_cb("ERR", msg)
            return False, msg

        try:
            self.log_cb("TUNNEL", f"Đang làm mới {provider_name} tunnel và cập nhật RELAY_WS_URL cho PHP...")
            self._terminate_proc(old_tunnel, f"{provider_name} Tunnel")
            self._terminate_proc(old_php, "PHP Web")

            if not proxy_alive:
                proxy_port = choose_proxy_port(proxy_port or PROXY_DEFAULT_PORT)
                ok_proxy, new_proxy, proxy_err = self._start_proxy_proc(node_exe, proxy_port)
                with self.lock:
                    self.proxy_proc = new_proxy
                    self.proxy_port = proxy_port
                if not ok_proxy:
                    self.log_cb("ERR", proxy_err)
                    return False, proxy_err

            ok_tunnel, new_tunnel, public_url, ws_or_err = self._start_tunnel(
                ssh_exe, proxy_port, active_provider, clean_sub
            )
            if not ok_tunnel:
                with self.lock:
                    self.public_url = None
                    self.public_ws_url = None
                    self.tunnel_expired = True
                self.log_cb("ERR", ws_or_err)
                return False, ws_or_err
            public_ws_url = ws_or_err

            php_cmd = [php_exe, "-S", f"0.0.0.0:{PHP_PORT}", "-t", PUBLIC_DIR, ROUTER_FILE]
            new_php = self._spawn_process(
                php_cmd, PROJECT_ROOT, extra_env={"RELAY_WS_URL": public_ws_url}
            )
            with self.lock:
                self.php_proc = new_php
            threading.Thread(
                target=self._stream_output,
                args=(new_php, "PHP", self._on_child_exit),
                daemon=True,
            ).start()

            time.sleep(0.5)
            if new_php.poll() is not None or new_tunnel.poll() is not None:
                with self.lock:
                    self.public_url = None
                    self.public_ws_url = None
                    self.tunnel_expired = True
                msg = "Không thể khởi động lại PHP/Tunnel sau khi đổi link. Xem chi tiết ở khung Log."
                self.log_cb("ERR", msg)
                return False, msg

            with self.lock:
                self.tunnel_provider = active_provider
                self.public_url = public_url
                self.public_ws_url = public_ws_url
                self.tunnel_subdomain = clean_sub
                self.tunnel_expired = False

            self.log_cb("SYS", f"Đã đổi link {provider_name} mới! Public HTTPS: {public_url}")
            self.log_cb("SYS", f"WebSocket WSS Relay: {public_ws_url}")
            return True, public_url
        finally:
            with self.lock:
                self._replacing_tunnel = False

    def _terminate_proc(self, proc, name):
        if proc is None or proc.poll() is not None:
            return
        try:
            proc.terminate()
            proc.wait(timeout=2.5)
        except subprocess.TimeoutExpired:
            try:
                proc.kill()
                proc.wait(timeout=1.5)
            except Exception as exc:
                self.log_cb("WARN", f"Không thể ép dừng {name}: {exc}")
        except Exception as exc:
            self.log_cb("WARN", f"Lỗi khi dừng {name}: {exc}")

    def stop(self):
        """Dừng an toàn Serveo Tunnel, Reverse Proxy, PHP Web Server và Node Relay."""
        with self.lock:
            self._stopping = True
            self._replacing_tunnel = False
            tunnel_proc = self.tunnel_proc
            proxy_proc = self.proxy_proc
            php_proc = self.php_proc
            relay_proc = self.relay_proc
            self.tunnel_proc = None
            self.proxy_proc = None
            self.php_proc = None
            self.relay_proc = None
            self.internet_mode = False
            self.tunnel_provider = PROVIDER_PINGGY
            self.public_url = None
            self.public_ws_url = None
            self.proxy_port = None
            self.tunnel_subdomain = ""
            self.tunnel_expired = False

        had_running = any(p is not None for p in (tunnel_proc, proxy_proc, php_proc, relay_proc))
        self._terminate_proc(tunnel_proc, "Internet Tunnel")
        self._terminate_proc(proxy_proc, "Local Reverse Proxy")
        self._terminate_proc(php_proc, "PHP Web")
        self._terminate_proc(relay_proc, "Node Relay")

        if had_running:
            self.log_cb("SYS", "Đã dừng an toàn toàn bộ Server, Reverse Proxy và Internet Tunnel.")

    def run_tests(self, on_done=None):
        """Chạy test_crdt.js và test_relay.js trong background thread."""

        def _worker():
            node_exe = resolve_node_executable()
            if not node_exe:
                self.log_cb("ERR", "Không tìm thấy node.exe để chạy test.")
                if on_done:
                    on_done(False)
                return

            all_ok = True
            for script in ("test_crdt.js", "test_relay.js"):
                self.log_cb("SYS", f"--- Đang chạy {script} ---")
                try:
                    proc = self._spawn_process([node_exe, script], RELAY_DIR)
                    with self.lock:
                        self.test_proc = proc
                    for raw_line in proc.stdout:
                        line = raw_line.rstrip("\r\n")
                        if line:
                            self.log_cb("TEST", line)
                    code = proc.wait()
                    if code != 0:
                        all_ok = False
                        self.log_cb("ERR", f"{script} thất bại (exit code {code}).")
                except Exception as exc:
                    all_ok = False
                    self.log_cb("ERR", f"Lỗi khi chạy {script}: {exc}")
                finally:
                    with self.lock:
                        self.test_proc = None
                if not all_ok:
                    break

            if all_ok:
                self.log_cb("SYS", "[HOÀN TẤT] Toàn bộ test CRDT LSEQ & WebSocket Relay đều PASS!")
            if on_done:
                on_done(all_ok)

        threading.Thread(target=_worker, daemon=True).start()


class ServerControlApp:
    """Giao diện Tkinter điều khiển và giám sát CodeSync Server."""

    def __init__(self, root):
        self.root = root
        self.root.title("CodeSync — Server Control Panel (NT533)")
        self.root.geometry("940x740")
        self.root.minsize(820, 640)
        self.root.configure(bg=COLORS["bg"])

        self.ui_queue = queue.Queue()
        self.manager = ServerManager(log_cb=self.enqueue_log)
        self.busy_action = False
        self.testing_running = False
        self.closed = False
        self._copy_lan_reset_after_id = None
        self._copy_pub_reset_after_id = None
        self._last_snapshot = {}

        self.internet_mode_var = tk.BooleanVar(value=True)
        self.provider_var = tk.StringVar(value=PROVIDER_LABELS[PROVIDER_PINGGY])
        self.subdomain_var = tk.StringVar(value="")
        self.public_url_var = tk.StringVar(value="(Chưa bật chế độ Internet)")

        self._configure_ttk_styles()
        self._build_ui()
        self._center_window(940, 740)

        self.root.protocol("WM_DELETE_WINDOW", self.on_close)
        atexit.register(self.manager.stop)

        self._refresh_lan_ips(log_result=False)
        self._log_startup_banner()

        # Bắt đầu luồng polling trạng thái không chặn UI & vòng lặp nhận queue
        threading.Thread(target=self._status_poll_loop, daemon=True).start()
        self.root.after(100, self._process_ui_queue)

    def _center_window(self, width, height):
        self.root.update_idletasks()
        sw = self.root.winfo_screenwidth()
        sh = self.root.winfo_screenheight()
        x = max(0, (sw - width) // 2)
        y = max(0, (sh - height) // 2)
        self.root.geometry(f"{width}x{height}+{x}+{y}")

    def _configure_ttk_styles(self):
        style = ttk.Style(self.root)
        try:
            style.theme_use("clam")
        except tk.TclError:
            pass

        style.configure(
            "Dark.TCombobox",
            fieldbackground=COLORS["surface_alt"],
            background=COLORS["btn_gray"],
            foreground=COLORS["text"],
            arrowcolor=COLORS["text"],
            bordercolor=COLORS["border"],
            lightcolor=COLORS["border"],
            darkcolor=COLORS["border"],
            padding=5,
        )
        style.map(
            "Dark.TCombobox",
            fieldbackground=[("readonly", COLORS["surface_alt"])],
            foreground=[("readonly", COLORS["text"])],
            selectbackground=[("readonly", COLORS["surface_alt"])],
            selectforeground=[("readonly", COLORS["text"])],
        )

    def _make_button(self, parent, text, bg, hover_bg, command, width=None):
        btn = tk.Button(
            parent,
            text=text,
            command=command,
            bg=bg,
            fg=COLORS["text"],
            activebackground=hover_bg,
            activeforeground=COLORS["text"],
            disabledforeground="#64748b",
            relief=tk.FLAT,
            bd=0,
            padx=14,
            pady=8,
            font=("Segoe UI", 9, "bold"),
            cursor="hand2",
        )
        if width:
            btn.configure(width=width)
        btn._base_bg = bg
        btn._hover_bg = hover_bg

        def _on_enter(_event):
            if btn["state"] != tk.DISABLED:
                btn.configure(bg=btn._hover_bg)

        def _on_leave(_event):
            btn.configure(bg=btn._base_bg)

        btn.bind("<Enter>", _on_enter)
        btn.bind("<Leave>", _on_leave)
        return btn

    def _build_ui(self):
        outer = tk.Frame(self.root, bg=COLORS["bg"], padx=18, pady=16)
        outer.pack(fill=tk.BOTH, expand=True)

        # 1. Header
        header = tk.Frame(outer, bg=COLORS["bg"])
        header.pack(fill=tk.X, pady=(0, 12))

        title_box = tk.Frame(header, bg=COLORS["bg"])
        title_box.pack(side=tk.LEFT, fill=tk.X, expand=True)
        tk.Label(
            title_box,
            text="CodeSync — Bảng Điều Khiển Server",
            bg=COLORS["bg"],
            fg=COLORS["text"],
            font=("Segoe UI", 16, "bold"),
            anchor="w",
        ).pack(anchor="w")
        tk.Label(
            title_box,
            text="Hệ tính toán phân bố (NT533)  •  PHP MVC (:8000) + Node.js Relay (:8765) + Pinggy/Serveo Tunnel",
            bg=COLORS["bg"],
            fg=COLORS["muted"],
            font=("Segoe UI", 9),
            anchor="w",
        ).pack(anchor="w", pady=(2, 0))

        self.overall_badge = tk.Label(
            header,
            text="● ĐANG KIỂM TRA...",
            bg=COLORS["surface"],
            fg=COLORS["muted"],
            font=("Segoe UI", 9, "bold"),
            padx=12,
            pady=6,
            highlightbackground=COLORS["border"],
            highlightthickness=1,
        )
        self.overall_badge.pack(side=tk.RIGHT, anchor="center")

        # 2. 4 Status Cards
        cards_row = tk.Frame(outer, bg=COLORS["bg"])
        cards_row.pack(fill=tk.X, pady=(0, 12))
        for col in range(4):
            cards_row.columnconfigure(col, weight=1, uniform="cards")

        self.mysql_status_lbl, self.mysql_sub_lbl = self._create_status_card(
            cards_row, 0, "MySQL Database (:3306)", "Cơ sở dữ liệu phòng & tài khoản"
        )
        self.php_status_lbl, self.php_sub_lbl = self._create_status_card(
            cards_row, 1, "PHP Web Server (:8000)", "Giao diện MVC & cấp phát JWT"
        )
        self.relay_status_lbl, self.relay_sub_lbl = self._create_status_card(
            cards_row, 2, "Node.js Relay (:8765)", "Chuyển tiếp gói tin LSEQ-CRDT"
        )
        self.tunnel_status_lbl, self.tunnel_sub_lbl = self._create_status_card(
            cards_row, 3, "Internet Tunnel (HTTPS)", "HTTPS/WSS cộng tác khác mạng"
        )

        # 3. Action Buttons Bar
        actions_frame = tk.Frame(outer, bg=COLORS["bg"])
        actions_frame.pack(fill=tk.X, pady=(0, 12))

        self.btn_start = self._make_button(
            actions_frame, "▶  Bật Server", COLORS["green"], COLORS["green_hover"], self.on_start_clicked
        )
        self.btn_start.pack(side=tk.LEFT, padx=(0, 8))

        self.btn_stop = self._make_button(
            actions_frame, "■  Tắt Server", COLORS["red"], COLORS["red_hover"], self.on_stop_clicked
        )
        self.btn_stop.pack(side=tk.LEFT, padx=(0, 8))
        self.btn_stop.configure(state=tk.DISABLED)

        self.btn_open_web = self._make_button(
            actions_frame, "🌐  Mở Web", COLORS["sky"], COLORS["sky_hover"], self.on_open_web
        )
        self.btn_open_web.pack(side=tk.LEFT, padx=(0, 8))

        self.btn_run_test = self._make_button(
            actions_frame, "🧪  Chạy Test", COLORS["violet"], COLORS["violet_hover"], self.on_run_tests
        )
        self.btn_run_test.pack(side=tk.LEFT, padx=(0, 8))

        self.btn_clear_log = self._make_button(
            actions_frame, "🗑  Xóa Log", COLORS["btn_gray"], COLORS["btn_gray_hover"], self.on_clear_log
        )
        self.btn_clear_log.pack(side=tk.RIGHT)

        # 4. Internet + LAN / Wi-Fi Share Card (4 rows)
        share_card = tk.Frame(
            outer,
            bg=COLORS["surface"],
            padx=14,
            pady=11,
            highlightbackground=COLORS["border"],
            highlightthickness=1,
        )
        share_card.pack(fill=tk.X, pady=(0, 12))

        # Row 1: Internet mode config
        net_cfg_row = tk.Frame(share_card, bg=COLORS["surface"])
        net_cfg_row.pack(fill=tk.X, pady=(0, 8))

        self.chk_internet = tk.Checkbutton(
            net_cfg_row,
            text="Chế độ Internet khác mạng (HTTPS/WSS)",
            variable=self.internet_mode_var,
            bg=COLORS["surface"],
            fg=COLORS["text"],
            activebackground=COLORS["surface"],
            activeforeground=COLORS["text"],
            selectcolor=COLORS["surface_alt"],
            font=("Segoe UI", 9, "bold"),
            cursor="hand2",
            bd=0,
            highlightthickness=0,
        )
        self.chk_internet.pack(side=tk.LEFT, padx=(0, 10))

        self.provider_combo = ttk.Combobox(
            net_cfg_row,
            textvariable=self.provider_var,
            values=[PROVIDER_LABELS[PROVIDER_PINGGY], PROVIDER_LABELS[PROVIDER_SERVEO]],
            state="readonly",
            style="Dark.TCombobox",
            font=("Segoe UI", 9),
            width=26,
        )
        self.provider_combo.pack(side=tk.LEFT, padx=(0, 10))
        self.provider_combo.bind("<<ComboboxSelected>>", self._on_provider_changed)

        tk.Label(
            net_cfg_row,
            text="Subdomain:",
            bg=COLORS["surface"],
            fg=COLORS["muted"],
            font=("Segoe UI", 9),
        ).pack(side=tk.LEFT, padx=(0, 5))

        self.subdomain_entry = tk.Entry(
            net_cfg_row,
            textvariable=self.subdomain_var,
            bg=COLORS["surface_alt"],
            fg=COLORS["text"],
            insertbackground=COLORS["text"],
            disabledbackground=COLORS["bg"],
            disabledforeground=COLORS["muted"],
            relief=tk.FLAT,
            font=("Consolas", 10),
            width=14,
            highlightbackground=COLORS["border"],
            highlightthickness=1,
        )
        self.subdomain_entry.pack(side=tk.LEFT, ipady=4, padx=(0, 8))
        self.subdomain_entry.configure(state=tk.DISABLED)

        self.btn_ssh_key = self._make_button(
            net_cfg_row, "🔑  SSH Key (Serveo)", COLORS["violet"], COLORS["violet_hover"], self.on_setup_ssh_key
        )
        self.btn_ssh_key.configure(pady=5)
        self.btn_ssh_key.pack(side=tk.RIGHT)

        # Row 2: Public HTTPS link
        pub_row = tk.Frame(share_card, bg=COLORS["surface"])
        pub_row.pack(fill=tk.X, pady=(0, 8))

        tk.Label(
            pub_row,
            text="Link Internet (HTTPS):",
            bg=COLORS["surface"],
            fg=COLORS["text"],
            font=("Segoe UI", 9, "bold"),
            width=19,
            anchor="w",
        ).pack(side=tk.LEFT, padx=(0, 8))

        self.public_url_entry = tk.Entry(
            pub_row,
            textvariable=self.public_url_var,
            state="readonly",
            readonlybackground=COLORS["surface_alt"],
            fg=COLORS["green"],
            relief=tk.FLAT,
            font=("Consolas", 10),
            highlightbackground=COLORS["border"],
            highlightthickness=1,
        )
        self.public_url_entry.pack(side=tk.LEFT, fill=tk.X, expand=True, ipady=5, padx=(0, 8))

        self.btn_copy_public = self._make_button(
            pub_row, "📋  Copy Link Web", COLORS["green"], COLORS["green_hover"], self.on_copy_public
        )
        self.btn_copy_public.configure(pady=5, state=tk.DISABLED)
        self.btn_copy_public.pack(side=tk.LEFT, padx=(0, 6))

        self.btn_reconnect_tunnel = self._make_button(
            pub_row, "↻  Đổi link", COLORS["btn_gray"], COLORS["btn_gray_hover"], self.on_reconnect_tunnel
        )
        self.btn_reconnect_tunnel.configure(pady=5, state=tk.DISABLED)
        self.btn_reconnect_tunnel.pack(side=tk.LEFT)

        # Row 3: LAN / Wi-Fi link
        lan_top = tk.Frame(share_card, bg=COLORS["surface"])
        lan_top.pack(fill=tk.X)

        tk.Label(
            lan_top,
            text="Link LAN / Wi-Fi:",
            bg=COLORS["surface"],
            fg=COLORS["text"],
            font=("Segoe UI", 9, "bold"),
            width=19,
            anchor="w",
        ).pack(side=tk.LEFT, padx=(0, 8))

        self.lan_url_var = tk.StringVar(value=f"http://127.0.0.1:{PHP_PORT}")
        self.lan_combo = ttk.Combobox(
            lan_top,
            textvariable=self.lan_url_var,
            state="readonly",
            style="Dark.TCombobox",
            font=("Consolas", 10),
            width=30,
        )
        self.lan_combo.pack(side=tk.LEFT, fill=tk.X, expand=True, padx=(0, 8))

        self.btn_copy_lan = self._make_button(
            lan_top, "📋  Copy LAN", COLORS["sky"], COLORS["sky_hover"], self.on_copy_lan
        )
        self.btn_copy_lan.configure(pady=5)
        self.btn_copy_lan.pack(side=tk.LEFT, padx=(0, 6))

        self.btn_refresh_ip = self._make_button(
            lan_top, "↻  Quét IP", COLORS["btn_gray"], COLORS["btn_gray_hover"], lambda: self._refresh_lan_ips(True)
        )
        self.btn_refresh_ip.configure(pady=5)
        self.btn_refresh_ip.pack(side=tk.LEFT)

        # Row 4: Hint footer
        tk.Label(
            share_card,
            text="Tài khoản demo (pass 123456): duynd@codesync.uit.edu.vn | duydnt@codesync.uit.edu.vn | admin@codesync.uit.edu.vn  •  Lần đầu mở link trên trình duyệt bấm Continue/Enter để vào web.",
            bg=COLORS["surface"],
            fg=COLORS["muted"],
            font=("Segoe UI", 8),
            anchor="w",
        ).pack(fill=tk.X, pady=(8, 0))

        # 5. Live Log Box
        log_header = tk.Frame(outer, bg=COLORS["bg"])
        log_header.pack(fill=tk.X, pady=(0, 5))
        tk.Label(
            log_header,
            text="Nhật ký hoạt động trực tiếp (Relay / PHP / Proxy / Tunnel / System)",
            bg=COLORS["bg"],
            fg=COLORS["text"],
            font=("Segoe UI", 9, "bold"),
        ).pack(side=tk.LEFT)
        tk.Label(
            log_header,
            text="Tự động cuộn • Đóng cửa sổ sẽ tự tắt toàn bộ server & tunnel",
            bg=COLORS["bg"],
            fg=COLORS["muted"],
            font=("Segoe UI", 8),
        ).pack(side=tk.RIGHT)

        log_wrap = tk.Frame(
            outer,
            bg=COLORS["log_bg"],
            highlightbackground=COLORS["border"],
            highlightthickness=1,
        )
        log_wrap.pack(fill=tk.BOTH, expand=True)

        self.log_box = scrolledtext.ScrolledText(
            log_wrap,
            wrap=tk.WORD,
            bg=COLORS["log_bg"],
            fg=COLORS["text"],
            insertbackground=COLORS["text"],
            font=("Consolas", 9),
            relief=tk.FLAT,
            bd=0,
            padx=10,
            pady=8,
            state=tk.DISABLED,
        )
        self.log_box.pack(fill=tk.BOTH, expand=True)

        self.log_box.tag_config("TIME", foreground="#64748b")
        self.log_box.tag_config("SYS", foreground="#38bdf8", font=("Consolas", 9, "bold"))
        self.log_box.tag_config("RELAY", foreground="#34d399")
        self.log_box.tag_config("PHP", foreground="#c4b5fd")
        self.log_box.tag_config("PROXY", foreground="#f472b6")
        self.log_box.tag_config("TUNNEL", foreground="#22d3ee")
        self.log_box.tag_config("TEST", foreground="#93c5fd")
        self.log_box.tag_config("WARN", foreground="#fbbf24")
        self.log_box.tag_config("ERR", foreground="#f87171", font=("Consolas", 9, "bold"))
        self.log_box.tag_config("MSG", foreground="#e2e8f0")

    def _create_status_card(self, parent, col, title, default_sub):
        if col == 0:
            padx = (0, 6)
        elif col == 3:
            padx = (6, 0)
        else:
            padx = (4, 4)
        card = tk.Frame(
            parent,
            bg=COLORS["surface"],
            padx=12,
            pady=10,
            highlightbackground=COLORS["border"],
            highlightthickness=1,
        )
        card.grid(row=0, column=col, sticky="nsew", padx=padx)

        tk.Label(
            card,
            text=title,
            bg=COLORS["surface"],
            fg=COLORS["muted"],
            font=("Segoe UI", 8, "bold"),
            anchor="w",
        ).pack(anchor="w")

        status_lbl = tk.Label(
            card,
            text="● Đang kiểm tra...",
            bg=COLORS["surface"],
            fg=COLORS["text"],
            font=("Segoe UI", 11, "bold"),
            anchor="w",
        )
        status_lbl.pack(anchor="w", pady=(3, 2))

        sub_lbl = tk.Label(
            card,
            text=default_sub,
            bg=COLORS["surface"],
            fg=COLORS["muted"],
            font=("Segoe UI", 8),
            anchor="w",
        )
        sub_lbl.pack(anchor="w")
        return status_lbl, sub_lbl

    def enqueue_log(self, tag, message):
        """Đưa dòng log vào queue an toàn từ bất kỳ thread nào."""
        ts = datetime.now().strftime("%H:%M:%S")
        self.ui_queue.put(("log", ts, tag, str(message)))

    def _append_log_to_widget(self, ts, tag, message):
        self.log_box.configure(state=tk.NORMAL)
        line_count = int(self.log_box.index("end-1c").split(".")[0])
        if line_count > MAX_LOG_LINES:
            self.log_box.delete("1.0", f"{line_count - MAX_LOG_LINES + 100}.0")

        tag_norm = (
            tag
            if tag in ("SYS", "RELAY", "PHP", "PROXY", "TUNNEL", "TEST", "WARN", "ERR")
            else "SYS"
        )
        msg_tag = tag_norm if tag_norm in ("WARN", "ERR") else "MSG"

        self.log_box.insert(tk.END, f"[{ts}] ", "TIME")
        self.log_box.insert(tk.END, f"[{tag_norm:<6}] ", tag_norm)
        self.log_box.insert(tk.END, f"{message}\n", msg_tag)
        self.log_box.see(tk.END)
        self.log_box.configure(state=tk.DISABLED)

    def _selected_provider(self):
        return PROVIDER_SERVEO if self.provider_var.get() == PROVIDER_LABELS[PROVIDER_SERVEO] else PROVIDER_PINGGY

    def _on_provider_changed(self, _event=None):
        is_serveo = self._selected_provider() == PROVIDER_SERVEO
        php_managed, relay_managed = self.manager.is_managed_running()
        if not self.busy_action and not (php_managed or relay_managed):
            self.subdomain_entry.configure(state=tk.NORMAL if is_serveo else tk.DISABLED)

    def _log_startup_banner(self):
        php_exe = resolve_php_executable() or "(Chưa tìm thấy PHP)"
        node_exe = resolve_node_executable() or "(Chưa tìm thấy Node.js)"
        ssh_exe = resolve_ssh_executable() or "(Chưa tìm thấy OpenSSH)"
        ssh_key = find_existing_ssh_pubkey() or "(Chưa có SSH key — bấm [🔑 SSH Key (Serveo)] nếu muốn dùng Serveo >10p)"
        self.enqueue_log("SYS", f"Thư mục đồ án: {PROJECT_ROOT}")
        self.enqueue_log("SYS", f"PHP phát hiện : {php_exe}")
        self.enqueue_log("SYS", f"Node phát hiện: {node_exe}")
        self.enqueue_log("SYS", f"SSH phát hiện : {ssh_exe}")
        self.enqueue_log("SYS", f"SSH Key       : {ssh_key}")
        self.enqueue_log(
            "SYS",
            "Nhấn [▶ Bật Server] để khởi động. Mặc định dùng Pinggy (60 phút, Port 443); có thể chọn Serveo nếu cần subdomain cố định.",
        )

    def _refresh_lan_ips(self, log_result=True):
        ips = get_lan_ipv4_addresses()
        urls = [f"http://{ip}:{PHP_PORT}" for ip in ips]
        self.lan_combo["values"] = urls
        current = self.lan_url_var.get()
        if current not in urls and urls:
            self.lan_url_var.set(urls[0])
        if log_result:
            self.enqueue_log("SYS", f"Đã quét lại IP LAN: {', '.join(urls)}")

    def _status_poll_loop(self):
        """Kiểm tra trạng thái MySQL, PHP, Node Relay định kỳ mỗi 1.5s ngoài UI thread."""
        while not self.closed:
            php_managed, relay_managed = self.manager.is_managed_running()
            php_pid, relay_pid = self.manager.get_managed_pids()

            mysql_up = is_port_open("127.0.0.1", MYSQL_PORT)
            php_port_up = is_port_open("127.0.0.1", PHP_PORT)
            relay_health = fetch_relay_health()
            relay_port_up = relay_health is not None or is_port_open("127.0.0.1", RELAY_PORT)
            tunnel_state = self.manager.get_tunnel_state()

            snapshot = {
                "mysql_up": mysql_up,
                "php_managed": php_managed,
                "php_pid": php_pid,
                "php_port_up": php_port_up,
                "relay_managed": relay_managed,
                "relay_pid": relay_pid,
                "relay_port_up": relay_port_up,
                "relay_health": relay_health,
                "tunnel": tunnel_state,
            }
            self.ui_queue.put(("status", snapshot))
            time.sleep(1.5)

    def _apply_status_snapshot(self, s):
        self._last_snapshot = s
        t = s["tunnel"]

        # MySQL card
        if s["mysql_up"]:
            self.mysql_status_lbl.configure(text="● Đang chạy", fg=COLORS["green"])
            self.mysql_sub_lbl.configure(text="Cổng 3306 sẵn sàng (WAMP/XAMPP)")
        else:
            self.mysql_status_lbl.configure(text="● Chưa bật", fg=COLORS["amber"])
            self.mysql_sub_lbl.configure(text="Hãy bật MySQL trong WAMP/XAMPP")

        # PHP card
        if s["php_managed"]:
            self.php_status_lbl.configure(text="● Đang chạy", fg=COLORS["green"])
            self.php_sub_lbl.configure(text=f"PID {s['php_pid']}  •  0.0.0.0:{PHP_PORT}")
        elif s["php_port_up"]:
            self.php_status_lbl.configure(text="● Chạy bên ngoài", fg=COLORS["amber"])
            self.php_sub_lbl.configure(text=f"Cổng {PHP_PORT} đang mở bởi tiến trình khác")
        else:
            self.php_status_lbl.configure(text="● Đã tắt", fg=COLORS["red"])
            self.php_sub_lbl.configure(text="Giao diện MVC & cấp phát JWT")

        # Relay card
        health = s["relay_health"]
        if s["relay_managed"] and health:
            rooms = health.get("active_rooms", 0)
            conns = health.get("total_connections", 0)
            uptime = health.get("uptime_sec", 0)
            self.relay_status_lbl.configure(text="● Đang chạy", fg=COLORS["green"])
            self.relay_sub_lbl.configure(text=f"Phòng: {rooms}  |  Kết nối: {conns}  |  {uptime}s")
        elif s["relay_managed"]:
            self.relay_status_lbl.configure(text="● Đang khởi động", fg=COLORS["amber"])
            self.relay_sub_lbl.configure(text=f"PID {s['relay_pid']}  •  Đang mở cổng {RELAY_PORT}")
        elif s["relay_port_up"]:
            self.relay_status_lbl.configure(text="● Chạy bên ngoài", fg=COLORS["amber"])
            self.relay_sub_lbl.configure(text=f"Cổng {RELAY_PORT} đang mở bởi tiến trình khác")
        else:
            self.relay_status_lbl.configure(text="● Đã tắt", fg=COLORS["red"])
            self.relay_sub_lbl.configure(text="Chuyển tiếp gói tin LSEQ-CRDT")

        # Tunnel card
        active_provider = t.get("provider", PROVIDER_PINGGY)
        provider_name = "Pinggy" if active_provider == PROVIDER_PINGGY else "Serveo"
        if t["internet_mode"] and t["tunnel_alive"] and not t["tunnel_expired"] and t["public_url"]:
            if active_provider == PROVIDER_PINGGY:
                sub_text = f"Pinggy • 60p • Proxy :{t['proxy_port']}"
            else:
                key_note = "Đã gắn key" if t["has_ssh_key"] else "10p ẩn danh"
                sub_text = f"Serveo • Proxy :{t['proxy_port']} • {key_note}"
            self.tunnel_status_lbl.configure(text="● Đang phát HTTPS", fg=COLORS["green"])
            self.tunnel_sub_lbl.configure(text=sub_text)
            self.public_url_var.set(t["public_url"])
        elif t["internet_mode"] and t["tunnel_expired"]:
            self.tunnel_status_lbl.configure(text="● Đã ngắt / Hết hạn", fg=COLORS["amber"])
            self.tunnel_sub_lbl.configure(text="Nhấn [↻ Đổi link] để kết nối lại")
            self.public_url_var.set(f"(Link {provider_name} đã ngắt — nhấn ↻ Đổi link)")
        elif t["internet_mode"]:
            self.tunnel_status_lbl.configure(text="● Đang kết nối...", fg=COLORS["amber"])
            self.tunnel_sub_lbl.configure(text=f"Đang chờ URL HTTPS từ {provider_name}")
            self.public_url_var.set(f"(Đang kết nối {provider_name}...)")
        else:
            self.tunnel_status_lbl.configure(text="● Tắt (chế độ LAN)", fg=COLORS["muted"])
            self.tunnel_sub_lbl.configure(text="HTTPS/WSS cộng tác khác mạng")
            self.public_url_var.set("(Chưa bật chế độ Internet)")

        # Overall badge & buttons state
        both_managed = s["php_managed"] and s["relay_managed"]
        any_managed = s["php_managed"] or s["relay_managed"] or t["proxy_alive"] or t["tunnel_alive"]
        selected_is_serveo = self._selected_provider() == PROVIDER_SERVEO

        if self.busy_action:
            self.overall_badge.configure(text="● ĐANG XỬ LÝ...", fg=COLORS["amber"])
            self.btn_start.configure(state=tk.DISABLED)
            self.btn_stop.configure(state=tk.DISABLED)
            self.chk_internet.configure(state=tk.DISABLED)
            self.provider_combo.configure(state=tk.DISABLED)
            self.subdomain_entry.configure(state=tk.DISABLED)
            self.btn_copy_public.configure(state=tk.DISABLED)
            self.btn_reconnect_tunnel.configure(state=tk.DISABLED)
        elif both_managed:
            if t["internet_mode"] and t["tunnel_alive"] and not t["tunnel_expired"]:
                self.overall_badge.configure(text=f"● ONLINE ({provider_name.upper()} + LAN)", fg=COLORS["green"])
            elif t["internet_mode"]:
                self.overall_badge.configure(text="● CHẠY NỘI BỘ (TUNNEL NGẮT)", fg=COLORS["amber"])
            else:
                self.overall_badge.configure(text="● HỆ THỐNG ĐANG CHẠY", fg=COLORS["green"])
            self.btn_start.configure(state=tk.DISABLED)
            self.btn_stop.configure(state=tk.NORMAL)
            self.chk_internet.configure(state=tk.DISABLED)
            self.provider_combo.configure(state=tk.DISABLED)
            self.subdomain_entry.configure(
                state=tk.NORMAL if (t["internet_mode"] and active_provider == PROVIDER_SERVEO) else tk.DISABLED
            )
            has_live_pub = bool(t["public_url"] and t["tunnel_alive"] and not t["tunnel_expired"])
            self.btn_copy_public.configure(state=tk.NORMAL if has_live_pub else tk.DISABLED)
            self.btn_reconnect_tunnel.configure(state=tk.NORMAL if t["internet_mode"] else tk.DISABLED)
        elif any_managed:
            self.overall_badge.configure(text="● CHẠY MỘT PHẦN", fg=COLORS["amber"])
            self.btn_start.configure(state=tk.DISABLED)
            self.btn_stop.configure(state=tk.NORMAL)
            self.chk_internet.configure(state=tk.DISABLED)
            self.provider_combo.configure(state=tk.DISABLED)
            self.subdomain_entry.configure(state=tk.DISABLED)
            self.btn_copy_public.configure(state=tk.DISABLED)
            self.btn_reconnect_tunnel.configure(state=tk.NORMAL if t["internet_mode"] else tk.DISABLED)
        elif s["php_port_up"] or s["relay_port_up"]:
            self.overall_badge.configure(text="● XUNG ĐỘT CỔNG", fg=COLORS["amber"])
            self.btn_start.configure(state=tk.NORMAL)
            self.btn_stop.configure(state=tk.DISABLED)
            self.chk_internet.configure(state=tk.NORMAL)
            self.provider_combo.configure(state="readonly")
            self.subdomain_entry.configure(state=tk.NORMAL if selected_is_serveo else tk.DISABLED)
            self.btn_copy_public.configure(state=tk.DISABLED)
            self.btn_reconnect_tunnel.configure(state=tk.DISABLED)
        else:
            self.overall_badge.configure(text="● SERVER ĐÃ TẮT", fg=COLORS["muted"])
            self.btn_start.configure(state=tk.NORMAL)
            self.btn_stop.configure(state=tk.DISABLED)
            self.chk_internet.configure(state=tk.NORMAL)
            self.provider_combo.configure(state="readonly")
            self.subdomain_entry.configure(state=tk.NORMAL if selected_is_serveo else tk.DISABLED)
            self.btn_copy_public.configure(state=tk.DISABLED)
            self.btn_reconnect_tunnel.configure(state=tk.DISABLED)

    def _process_ui_queue(self):
        if self.closed:
            return
        try:
            while True:
                item = self.ui_queue.get_nowait()
                kind = item[0]
                if kind == "log":
                    _, ts, tag, message = item
                    self._append_log_to_widget(ts, tag, message)
                elif kind == "status":
                    _, snapshot = item
                    self._apply_status_snapshot(snapshot)
                elif kind == "start_done":
                    _, ok, err_msg = item
                    self.busy_action = False
                    if not ok and err_msg:
                        messagebox.showwarning("Không thể bật Server", err_msg, parent=self.root)
                elif kind == "stop_done":
                    self.busy_action = False
                elif kind == "reconnect_done":
                    _, ok, msg = item
                    self.busy_action = False
                    if not ok and msg:
                        messagebox.showwarning("Không thể đổi link Tunnel", msg, parent=self.root)
                elif kind == "test_done":
                    self.testing_running = False
                    self.btn_run_test.configure(state=tk.NORMAL)
        except queue.Empty:
            pass

        if not self.closed:
            self.root.after(100, self._process_ui_queue)

    def on_start_clicked(self):
        if self.busy_action:
            return
        enable_internet = bool(self.internet_mode_var.get())
        provider = self._selected_provider()
        subdomain = self.subdomain_var.get().strip()
        self.busy_action = True
        self.btn_start.configure(state=tk.DISABLED)
        self.btn_stop.configure(state=tk.DISABLED)
        self.btn_reconnect_tunnel.configure(state=tk.DISABLED)
        self.overall_badge.configure(text="● ĐANG KHỞI ĐỘNG...", fg=COLORS["amber"])

        def _worker():
            ok, err_msg = self.manager.start(
                enable_internet=enable_internet, subdomain=subdomain, provider=provider
            )
            self.ui_queue.put(("start_done", ok, err_msg))

        threading.Thread(target=_worker, daemon=True).start()

    def on_stop_clicked(self):
        if self.busy_action:
            return
        self.busy_action = True
        self.btn_start.configure(state=tk.DISABLED)
        self.btn_stop.configure(state=tk.DISABLED)
        self.btn_reconnect_tunnel.configure(state=tk.DISABLED)
        self.overall_badge.configure(text="● ĐANG DỪNG...", fg=COLORS["amber"])

        def _worker():
            self.manager.stop()
            self.ui_queue.put(("stop_done",))

        threading.Thread(target=_worker, daemon=True).start()

    def on_reconnect_tunnel(self):
        if self.busy_action:
            return
        provider = self.manager.get_tunnel_state().get("provider", self._selected_provider())
        subdomain = self.subdomain_var.get().strip()
        self.busy_action = True
        self.btn_reconnect_tunnel.configure(state=tk.DISABLED)
        self.btn_copy_public.configure(state=tk.DISABLED)
        self.overall_badge.configure(text="● ĐANG ĐỔI LINK...", fg=COLORS["amber"])

        def _worker():
            ok, msg = self.manager.reconnect_tunnel(subdomain=subdomain, provider=provider)
            self.ui_queue.put(("reconnect_done", ok, msg))

        threading.Thread(target=_worker, daemon=True).start()

    def on_setup_ssh_key(self):
        ok, key_path, key_or_err, created = ensure_ssh_public_key()
        if not ok:
            self.enqueue_log("ERR", key_or_err)
            messagebox.showwarning("Lỗi SSH Key", key_or_err, parent=self.root)
            return

        self.root.clipboard_clear()
        self.root.clipboard_append(key_or_err)
        self.root.update_idletasks()
        action_text = "Đã tạo mới và copy" if created else "Đã tìm thấy và copy"
        self.enqueue_log("SYS", f"{action_text} SSH public key ({key_path}) vào clipboard.")

        open_now = messagebox.askyesno(
            "Đã copy SSH Key vào Clipboard",
            f"{action_text} SSH public key:\n{key_path}\n\n"
            "Để gỡ giới hạn 10 phút của Serveo (và đặt subdomain riêng):\n"
            "1. Mở trang Serveo SSH Keys (miễn phí)\n"
            "2. Đăng nhập tài khoản Serveo\n"
            "3. Dán (Ctrl+V) key đã copy rồi lưu lại\n\n"
            "Bạn có muốn mở trang Serveo SSH Keys ngay bây giờ không?",
            parent=self.root,
        )
        if open_now:
            webbrowser.open(SERVEO_KEYS_URL)
            self.enqueue_log("SYS", f"Đã mở trình duyệt tại {SERVEO_KEYS_URL}")

    def on_open_web(self):
        t = self.manager.get_tunnel_state()
        if t["internet_mode"] and t["tunnel_alive"] and not t["tunnel_expired"] and t["public_url"]:
            url = t["public_url"]
        else:
            url = f"http://127.0.0.1:{PHP_PORT}"
            if not is_port_open("127.0.0.1", PHP_PORT):
                self.enqueue_log("WARN", "PHP Web Server chưa bật — hãy nhấn [▶ Bật Server] trước khi dùng web.")
        webbrowser.open(url)
        self.enqueue_log("SYS", f"Đã mở trình duyệt tại {url}")

    def on_copy_public(self):
        t = self.manager.get_tunnel_state()
        url = (t.get("public_url") or "").strip()
        if not url:
            return
        self.root.clipboard_clear()
        self.root.clipboard_append(url)
        self.root.update_idletasks()
        self.enqueue_log("SYS", f"Đã copy link Internet HTTPS vào clipboard: {url}")

        if self._copy_pub_reset_after_id is not None:
            self.root.after_cancel(self._copy_pub_reset_after_id)
        self.btn_copy_public.configure(text="✓  Đã copy!")
        self._copy_pub_reset_after_id = self.root.after(
            2000, lambda: self.btn_copy_public.configure(text="📋  Copy Link Web")
        )

    def on_copy_lan(self):
        url = self.lan_url_var.get().strip()
        if not url:
            return
        self.root.clipboard_clear()
        self.root.clipboard_append(url)
        self.root.update_idletasks()
        self.enqueue_log("SYS", f"Đã copy link LAN vào clipboard: {url}")

        if self._copy_lan_reset_after_id is not None:
            self.root.after_cancel(self._copy_lan_reset_after_id)
        self.btn_copy_lan.configure(text="✓  Đã copy!")
        self._copy_lan_reset_after_id = self.root.after(
            2000, lambda: self.btn_copy_lan.configure(text="📋  Copy LAN")
        )

    def on_run_tests(self):
        if self.testing_running:
            return
        self.testing_running = True
        self.btn_run_test.configure(state=tk.DISABLED)
        self.manager.run_tests(on_done=lambda _ok: self.ui_queue.put(("test_done",)))

    def on_clear_log(self):
        self.log_box.configure(state=tk.NORMAL)
        self.log_box.delete("1.0", tk.END)
        self.log_box.configure(state=tk.DISABLED)

    def on_close(self):
        if self.closed:
            return
        self.closed = True
        try:
            self.manager.stop()
        finally:
            self.root.destroy()


def main():
    root = tk.Tk()
    ServerControlApp(root)
    root.mainloop()


if __name__ == "__main__":
    main()
