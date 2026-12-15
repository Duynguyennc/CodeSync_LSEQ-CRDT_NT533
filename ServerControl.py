"""
CodeSync — Server Control Panel (NT533)
Giao diện Desktop giúp Bật/Tắt nhanh PHP Web Server (:8000) & Node.js WebSocket Relay (:8765),
theo dõi trạng thái MySQL (:3306), copy link LAN/Wi-Fi, chạy unit/integration test và xem log trực tiếp.
Chỉ sử dụng thư viện chuẩn Python (100% stdlib, không cần cài thêm package).
"""

import atexit
from datetime import datetime
import glob
import ipaddress
import json
import os
import queue
import shutil
import socket
import subprocess
import sys
import threading
import time
import tkinter as tk
from tkinter import messagebox, scrolledtext, ttk
import urllib.error
import urllib.request
import webbrowser


PROJECT_ROOT = os.path.dirname(os.path.abspath(__file__))
RELAY_DIR = os.path.join(PROJECT_ROOT, "realtime-relay")
PUBLIC_DIR = os.path.join(PROJECT_ROOT, "public")
ROUTER_FILE = os.path.join(PUBLIC_DIR, "router.php")

MYSQL_PORT = 3306
PHP_PORT = 8000
RELAY_PORT = 8765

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
    """Quản lý vòng đời tiến trình con PHP Web Server, Node Relay và chạy test."""

    def __init__(self, log_cb):
        self.log_cb = log_cb
        self.lock = threading.Lock()
        self.php_proc = None
        self.relay_proc = None
        self.test_proc = None
        self._stopping = False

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

    def _spawn_process(self, cmd, cwd):
        env = os.environ.copy()
        env["PYTHONIOENCODING"] = "utf-8"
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
            if on_unexpected_exit and not self._stopping and code is not None:
                on_unexpected_exit(tag, code)

    def _on_child_exit(self, tag, exit_code):
        if self._stopping:
            return
        level = "SYS" if exit_code == 0 else "ERR"
        self.log_cb(level, f"{tag} đã thoát (exit code {exit_code}).")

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

    def start(self):
        """Khởi động Node Relay (:8765) và PHP Web Server (:8000)."""
        with self.lock:
            if (self.php_proc and self.php_proc.poll() is None) or (
                self.relay_proc and self.relay_proc.poll() is None
            ):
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

            self._stopping = False

        ok_deps, deps_err = self._ensure_node_modules()
        if not ok_deps:
            self.log_cb("ERR", deps_err)
            return False, deps_err

        if not is_port_open("127.0.0.1", MYSQL_PORT):
            self.log_cb(
                "WARN",
                "MySQL (:3306) hiện chưa bật! Hãy mở WAMP/XAMPP và Start MySQL để đăng nhập/lưu phòng.",
            )

        self.log_cb("SYS", f"Đang khởi động Node Relay (:8765) và PHP Web (:8000)...")
        self.log_cb("SYS", f"PHP sử dụng: {php_exe}")

        try:
            relay_proc = self._spawn_process([node_exe, "server.js"], RELAY_DIR)
            php_cmd = [php_exe, "-S", f"0.0.0.0:{PHP_PORT}", "-t", PUBLIC_DIR, ROUTER_FILE]
            php_proc = self._spawn_process(php_cmd, PROJECT_ROOT)
        except Exception as exc:
            self.log_cb("ERR", f"Không thể khởi chạy tiến trình server: {exc}")
            return False, str(exc)

        with self.lock:
            self.relay_proc = relay_proc
            self.php_proc = php_proc

        threading.Thread(
            target=self._stream_output,
            args=(relay_proc, "RELAY", self._on_child_exit),
            daemon=True,
        ).start()
        threading.Thread(
            target=self._stream_output,
            args=(php_proc, "PHP", self._on_child_exit),
            daemon=True,
        ).start()

        # Chờ ngắn để xác nhận cả 2 tiến trình sống ổn định
        time.sleep(0.65)
        if relay_proc.poll() is not None or php_proc.poll() is not None:
            self.stop()
            msg = "Một trong hai server đã tắt ngay khi vừa khởi động. Xem chi tiết ở khung Log."
            self.log_cb("ERR", msg)
            return False, msg

        self.log_cb("SYS", f"Server đã sẵn sàng! Local: http://127.0.0.1:{PHP_PORT} | Relay: ws://0.0.0.0:{RELAY_PORT}/ws")
        return True, ""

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
        """Dừng an toàn cả Node Relay và PHP Web Server."""
        with self.lock:
            self._stopping = True
            relay_proc = self.relay_proc
            php_proc = self.php_proc
            self.relay_proc = None
            self.php_proc = None

        had_running = (relay_proc is not None) or (php_proc is not None)
        self._terminate_proc(relay_proc, "Node Relay")
        self._terminate_proc(php_proc, "PHP Web")

        if had_running:
            self.log_cb("SYS", "Đã dừng an toàn PHP Web Server (:8000) và Node.js Relay (:8765).")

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
        self.root.geometry("900x650")
        self.root.minsize(790, 550)
        self.root.configure(bg=COLORS["bg"])

        self.ui_queue = queue.Queue()
        self.manager = ServerManager(log_cb=self.enqueue_log)
        self.busy_action = False
        self.testing_running = False
        self.closed = False
        self._copy_reset_after_id = None
        self._last_snapshot = {}

        self._configure_ttk_styles()
        self._build_ui()
        self._center_window(900, 650)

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
            text="Hệ tính toán phân bố (NT533)  •  PHP MVC (:8000) + Node.js WebSocket Relay (:8765)",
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

        # 2. 3 Status Cards
        cards_row = tk.Frame(outer, bg=COLORS["bg"])
        cards_row.pack(fill=tk.X, pady=(0, 12))
        for col in range(3):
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
            actions_frame, "🌐  Mở Web Local", COLORS["sky"], COLORS["sky_hover"], self.on_open_web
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

        # 4. LAN / Wi-Fi Share Card
        lan_card = tk.Frame(
            outer,
            bg=COLORS["surface"],
            padx=14,
            pady=11,
            highlightbackground=COLORS["border"],
            highlightthickness=1,
        )
        lan_card.pack(fill=tk.X, pady=(0, 12))

        lan_top = tk.Frame(lan_card, bg=COLORS["surface"])
        lan_top.pack(fill=tk.X)

        tk.Label(
            lan_top,
            text="Link truy cập mạng LAN / Wi-Fi:",
            bg=COLORS["surface"],
            fg=COLORS["text"],
            font=("Segoe UI", 9, "bold"),
        ).pack(side=tk.LEFT, padx=(0, 10))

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
            lan_top, "📋  Copy Link LAN", COLORS["sky"], COLORS["sky_hover"], self.on_copy_lan
        )
        self.btn_copy_lan.configure(pady=5)
        self.btn_copy_lan.pack(side=tk.LEFT, padx=(0, 6))

        self.btn_refresh_ip = self._make_button(
            lan_top, "↻  Làm mới IP", COLORS["btn_gray"], COLORS["btn_gray_hover"], lambda: self._refresh_lan_ips(True)
        )
        self.btn_refresh_ip.configure(pady=5)
        self.btn_refresh_ip.pack(side=tk.LEFT)

        tk.Label(
            lan_card,
            text="Tài khoản demo (mật khẩu 123456):  duynd@codesync.uit.edu.vn  |  duydnt@codesync.uit.edu.vn  |  admin@codesync.uit.edu.vn",
            bg=COLORS["surface"],
            fg=COLORS["muted"],
            font=("Segoe UI", 8),
            anchor="w",
        ).pack(fill=tk.X, pady=(7, 0))

        # 5. Live Log Box
        log_header = tk.Frame(outer, bg=COLORS["bg"])
        log_header.pack(fill=tk.X, pady=(0, 5))
        tk.Label(
            log_header,
            text="Nhật ký hoạt động trực tiếp (Relay / PHP / System)",
            bg=COLORS["bg"],
            fg=COLORS["text"],
            font=("Segoe UI", 9, "bold"),
        ).pack(side=tk.LEFT)
        tk.Label(
            log_header,
            text="Tự động cuộn • Đóng cửa sổ sẽ tự tắt server",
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
        self.log_box.tag_config("TEST", foreground="#93c5fd")
        self.log_box.tag_config("WARN", foreground="#fbbf24")
        self.log_box.tag_config("ERR", foreground="#f87171", font=("Consolas", 9, "bold"))
        self.log_box.tag_config("MSG", foreground="#e2e8f0")

    def _create_status_card(self, parent, col, title, default_sub):
        padx = (0, 8) if col == 0 else ((4, 4) if col == 1 else (8, 0))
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

        tag_norm = tag if tag in ("SYS", "RELAY", "PHP", "TEST", "WARN", "ERR") else "SYS"
        msg_tag = tag_norm if tag_norm in ("WARN", "ERR") else "MSG"

        self.log_box.insert(tk.END, f"[{ts}] ", "TIME")
        self.log_box.insert(tk.END, f"[{tag_norm:<5}] ", tag_norm)
        self.log_box.insert(tk.END, f"{message}\n", msg_tag)
        self.log_box.see(tk.END)
        self.log_box.configure(state=tk.DISABLED)

    def _log_startup_banner(self):
        php_exe = resolve_php_executable() or "(Chưa tìm thấy PHP)"
        node_exe = resolve_node_executable() or "(Chưa tìm thấy Node.js)"
        self.enqueue_log("SYS", f"Thư mục đồ án: {PROJECT_ROOT}")
        self.enqueue_log("SYS", f"PHP phát hiện : {php_exe}")
        self.enqueue_log("SYS", f"Node phát hiện: {node_exe}")
        self.enqueue_log("SYS", "Nhấn [▶ Bật Server] để khởi động PHP Web (:8000) và Node Relay (:8765).")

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

            snapshot = {
                "mysql_up": mysql_up,
                "php_managed": php_managed,
                "php_pid": php_pid,
                "php_port_up": php_port_up,
                "relay_managed": relay_managed,
                "relay_pid": relay_pid,
                "relay_port_up": relay_port_up,
                "relay_health": relay_health,
            }
            self.ui_queue.put(("status", snapshot))
            time.sleep(1.5)

    def _apply_status_snapshot(self, s):
        self._last_snapshot = s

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

        # Overall badge & buttons state
        both_managed = s["php_managed"] and s["relay_managed"]
        any_managed = s["php_managed"] or s["relay_managed"]

        if self.busy_action:
            self.overall_badge.configure(text="● ĐANG XỬ LÝ...", fg=COLORS["amber"])
            self.btn_start.configure(state=tk.DISABLED)
            self.btn_stop.configure(state=tk.DISABLED)
        elif both_managed:
            self.overall_badge.configure(text="● HỆ THỐNG ĐANG CHẠY", fg=COLORS["green"])
            self.btn_start.configure(state=tk.DISABLED)
            self.btn_stop.configure(state=tk.NORMAL)
        elif any_managed:
            self.overall_badge.configure(text="● CHẠY MỘT PHẦN", fg=COLORS["amber"])
            self.btn_start.configure(state=tk.DISABLED)
            self.btn_stop.configure(state=tk.NORMAL)
        elif s["php_port_up"] or s["relay_port_up"]:
            self.overall_badge.configure(text="● XUNG ĐỘT CỔNG", fg=COLORS["amber"])
            self.btn_start.configure(state=tk.NORMAL)
            self.btn_stop.configure(state=tk.DISABLED)
        else:
            self.overall_badge.configure(text="● SERVER ĐÃ TẮT", fg=COLORS["muted"])
            self.btn_start.configure(state=tk.NORMAL)
            self.btn_stop.configure(state=tk.DISABLED)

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
        self.busy_action = True
        self.btn_start.configure(state=tk.DISABLED)
        self.btn_stop.configure(state=tk.DISABLED)
        self.overall_badge.configure(text="● ĐANG KHỞI ĐỘNG...", fg=COLORS["amber"])

        def _worker():
            ok, err_msg = self.manager.start()
            self.ui_queue.put(("start_done", ok, err_msg))

        threading.Thread(target=_worker, daemon=True).start()

    def on_stop_clicked(self):
        if self.busy_action:
            return
        self.busy_action = True
        self.btn_start.configure(state=tk.DISABLED)
        self.btn_stop.configure(state=tk.DISABLED)
        self.overall_badge.configure(text="● ĐANG DỪNG...", fg=COLORS["amber"])

        def _worker():
            self.manager.stop()
            self.ui_queue.put(("stop_done",))

        threading.Thread(target=_worker, daemon=True).start()

    def on_open_web(self):
        url = f"http://127.0.0.1:{PHP_PORT}"
        if not is_port_open("127.0.0.1", PHP_PORT):
            self.enqueue_log("WARN", "PHP Web Server chưa bật — hãy nhấn [▶ Bật Server] trước khi dùng web.")
        webbrowser.open(url)
        self.enqueue_log("SYS", f"Đã mở trình duyệt tại {url}")

    def on_copy_lan(self):
        url = self.lan_url_var.get().strip()
        if not url:
            return
        self.root.clipboard_clear()
        self.root.clipboard_append(url)
        self.root.update_idletasks()
        self.enqueue_log("SYS", f"Đã copy link LAN vào clipboard: {url}")

        if self._copy_reset_after_id is not None:
            self.root.after_cancel(self._copy_reset_after_id)
        self.btn_copy_lan.configure(text="✓  Đã copy!")
        self._copy_reset_after_id = self.root.after(
            2000, lambda: self.btn_copy_lan.configure(text="📋  Copy Link LAN")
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
