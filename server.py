"""
网页版的 host + 路由（只用 Python 标准库，无需 pip install）。

    python server.py                  # 默认 http://127.0.0.1:8000
    python server.py --port 9000

路由：
    /                 总览
    /create /hd /sign /balance /logs /send   每个功能一页
    /static/<file>    共享的 css / js
    /api/<action>     转给 web/api.php（通过 php-cgi 执行），链上逻辑仍全部在 PHP

页面 = web/layout.html 外壳 + web/pages/<页>.html 片段，由本文件拼起来。

找 php-cgi 的顺序：环境变量 PHP_CGI → PATH 里的 php-cgi。
仅测试网教学：默认只监听 127.0.0.1，别对公网开放。
"""

import argparse
import html
import json
import mimetypes
import os
import re
import shutil
import subprocess
import sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import urlsplit

ROOT = Path(__file__).resolve().parent
WEB = ROOT / "web"
PAGES = WEB / "pages"
STATIC = WEB / "static"
API_PHP = WEB / "api.php"

# 路由表：path -> (页面片段, 标题, 导航分组)
#   分组 off=离线 / net=连链 / None=不进导航分组（总览）
ROUTES = {
    "/":          ("home.html",      "总览",            None),
    "/create":    ("create.html",    "创建钱包",         "off"),
    "/hd":        ("hd.html",        "HD 钱包",          "off"),
    "/sign":      ("sign.html",      "签名登录",         "off"),
    "/balance":   ("balance.html",   "查余额",           "net"),
    "/logs":      ("logs.html",      "Logs",             "net"),
    "/subscribe": ("subscribe.html", "实时订阅",          "net"),
    "/send":      ("send.html",      "转账",             "net"),
    "/eip7702":   ("eip7702.html",   "7702 委托",         "net"),
    "/batch":     ("batch.html",     "7702 批量执行",      "net"),
    "/sponsor":   ("sponsor.html",   "7702 代付 gas",      "net"),
}

API_ACTION = re.compile(r"^/api/([a-z_]+)$")
API_TIMEOUT = 180  # 转账要等广播，给足时间


def find_php_cgi() -> str:
    exe = os.environ.get("PHP_CGI") or shutil.which("php-cgi")
    if not exe:
        sys.exit("找不到 php-cgi：请把它加到 PATH，或设置环境变量 PHP_CGI=<php-cgi 完整路径>")
    return exe


def run_php_cgi(exe: str, *args: str) -> subprocess.CompletedProcess:
    try:
        return subprocess.run([exe, *args], capture_output=True, timeout=15)
    except (OSError, subprocess.TimeoutExpired) as e:
        sys.exit(f"运行 {exe} {' '.join(args)} 失败: {e}")


def check_env(exe: str) -> str:
    """启动自检，返回 PHP 版本行。

    要求 PHP 什么版本、哪些扩展，这里一个都不写死：直接让 php-cgi 跑一遍
    Composer 生成的 vendor/composer/platform_check.php（由 composer.json 的
    require + config.platform-check 生成），以 Composer 为唯一标准，免得多处各写一份对不上。

    必须用 php-cgi 本身来跑：它读的 php.ini 可能和命令行 php 不是同一个。
    """
    platform_check = ROOT / "vendor" / "composer" / "platform_check.php"
    if not (ROOT / "vendor" / "autoload.php").is_file() or not platform_check.is_file():
        sys.exit("缺少 vendor/ 依赖：请先在项目根目录执行 composer install")

    version = (run_php_cgi(exe, "-v").stdout.decode("utf-8", "replace").splitlines() or ["（未知版本）"])[0]

    # 不满足时 platform_check 会抛 RuntimeException；用纯文本错误格式，再把 Composer 那句说明抠出来
    r = run_php_cgi(exe, "-q", "-d", "display_errors=1", "-d", "html_errors=0", "-d", "log_errors=0",
                    "-f", str(platform_check))
    out = (r.stdout + r.stderr).decode("utf-8", "replace").strip()
    if r.returncode != 0 or out:
        m = re.search(r"Composer detected issues in your platform:\s*(.*?)\s+in \S*platform_check\.php", out, re.S)
        if m:
            out = m.group(1).strip()
        info = run_php_cgi(exe, "-i").stdout.decode("utf-8", "replace")
        m = re.search(r"Loaded Configuration File\s*(?:</td><td[^>]*>)?\s*([^<\n]+)", info)
        ini = m.group(1).strip() if m else "（未找到，php-cgi 可能没加载任何 php.ini）"
        sys.exit(
            "php-cgi 的环境不满足依赖要求：\n\n"
            f"{out or '（platform_check 失败，无输出）'}\n\n"
            f"  php-cgi:  {exe}\n"
            f"            {version}\n"
            f"  php.ini:  {ini}\n\n"
            "缺扩展就在这个 php.ini 里启用（如 extension=gmp）；版本不够就换更新的 PHP。"
        )
    return version


def render_nav(current: str) -> str:
    parts, last_group = [], None
    for path, (_, title, group) in ROUTES.items():
        if group != last_group and last_group is not None:
            parts.append('<span class="sep"></span>')
        last_group = group
        dot = {"off": '<span class="dot-off">●</span> ', "net": '<span class="dot-net">●</span> '}.get(group, "")
        cls = ' class="active"' if path == current else ""
        parts.append(f'<a href="{path}"{cls}>{dot}{html.escape(title)}</a>')
    return "".join(parts)


def render_page(path: str) -> bytes:
    fragment, title, _ = ROUTES[path]
    layout = (WEB / "layout.html").read_text(encoding="utf-8")
    content = (PAGES / fragment).read_text(encoding="utf-8")
    out = (layout
           .replace("{{title}}", html.escape(title))
           .replace("{{nav}}", render_nav(path))
           .replace("{{content}}", content))
    return out.encode("utf-8")


class Handler(BaseHTTPRequestHandler):
    php_cgi = "php-cgi"
    server_version = "web3tut/1.0"

    # ---------- 入口 ----------
    def do_GET(self):
        self.dispatch()

    def do_POST(self):
        self.dispatch()

    def dispatch(self):
        url = urlsplit(self.path)
        path = url.path.rstrip("/") or "/"

        m = API_ACTION.match(path)
        if m:
            return self.handle_api(m.group(1), url.query)
        if self.command != "GET":
            return self.send_text(405, "Method Not Allowed")
        if path in ROUTES:
            return self.send_bytes(200, render_page(path), "text/html; charset=utf-8")
        if path.startswith("/static/"):
            return self.handle_static(path[len("/static/"):])
        self.send_text(404, f"404 没有这个页面: {path}")

    # ---------- 静态文件：只允许 web/static 目录内 ----------
    def handle_static(self, rel: str):
        target = (STATIC / rel).resolve()
        if STATIC.resolve() not in target.parents or not target.is_file():
            return self.send_text(404, "Not Found")
        ctype = mimetypes.guess_type(target.name)[0] or "application/octet-stream"
        if ctype.startswith("text/") or ctype.endswith("javascript"):
            ctype += "; charset=utf-8"
        self.send_bytes(200, target.read_bytes(), ctype)

    # ---------- API：按 CGI 规范调 php-cgi 执行 web/api.php ----------
    def handle_api(self, action: str, query: str):
        length = int(self.headers.get("Content-Length") or 0)
        body = self.rfile.read(length) if length else b""

        env = {
            **os.environ,
            "GATEWAY_INTERFACE": "CGI/1.1",
            "SERVER_PROTOCOL": "HTTP/1.1",
            "SERVER_SOFTWARE": self.server_version,
            "REQUEST_METHOD": self.command,
            "SCRIPT_FILENAME": str(API_PHP),
            "SCRIPT_NAME": "/api.php",
            "REQUEST_URI": self.path,
            "QUERY_STRING": f"action={action}" + (f"&{query}" if query else ""),
            "CONTENT_TYPE": self.headers.get("Content-Type", ""),
            "CONTENT_LENGTH": str(len(body)),
            "REMOTE_ADDR": self.client_address[0],
            "REDIRECT_STATUS": "200",  # php-cgi 的 cgi.force_redirect 要求有这个
        }
        try:
            proc = subprocess.run([self.php_cgi], input=body, env=env,
                                  capture_output=True, timeout=API_TIMEOUT, cwd=str(WEB))
        except subprocess.TimeoutExpired:
            return self.send_json_error(504, "后端 PHP 超时")
        except OSError as e:
            return self.send_json_error(500, f"启动 php-cgi 失败: {e}")

        if proc.stderr:
            sys.stderr.write(proc.stderr.decode("utf-8", "replace"))

        # CGI 输出 = 头部 + 空行 + 正文
        raw = proc.stdout
        sep = raw.find(b"\r\n\r\n")
        sep_len = 4
        if sep < 0:
            sep, sep_len = raw.find(b"\n\n"), 2
        if sep < 0:
            return self.send_json_error(502, "php-cgi 输出无法解析")
        head, payload = raw[:sep].decode("latin-1"), raw[sep + sep_len:]

        status, headers = 200, []
        for line in head.splitlines():
            if ":" not in line:
                continue
            k, v = line.split(":", 1)
            k, v = k.strip(), v.strip()
            if k.lower() == "status":
                status = int(v.split()[0])
            elif k.lower() not in ("content-length", "x-powered-by"):
                headers.append((k, v))

        self.send_response(status)
        for k, v in headers:
            self.send_header(k, v)
        self.send_header("Content-Length", str(len(payload)))
        self.end_headers()
        self.wfile.write(payload)

    # ---------- 小工具 ----------
    def send_bytes(self, code: int, data: bytes, ctype: str):
        self.send_response(code)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def send_text(self, code: int, msg: str):
        self.send_bytes(code, msg.encode("utf-8"), "text/plain; charset=utf-8")

    def send_json_error(self, code: int, msg: str):
        data = json.dumps({"ok": False, "error": msg}, ensure_ascii=False).encode("utf-8")
        self.send_bytes(code, data, "application/json; charset=utf-8")


def main():
    ap = argparse.ArgumentParser(description="web3 钱包教程网页版")
    ap.add_argument("--host", default="127.0.0.1", help="监听地址（默认只本机）")
    ap.add_argument("--port", type=int, default=8000)
    args = ap.parse_args()

    Handler.php_cgi = find_php_cgi()
    version = check_env(Handler.php_cgi)
    srv = ThreadingHTTPServer((args.host, args.port), Handler)
    print(f"php-cgi: {Handler.php_cgi}")
    print(f"         {version}（版本、扩展已通过 Composer 平台检查）")
    print(f"打开 http://{args.host}:{args.port}   （Ctrl+C 退出）")
    try:
        srv.serve_forever()
    except KeyboardInterrupt:
        pass


if __name__ == "__main__":
    main()
