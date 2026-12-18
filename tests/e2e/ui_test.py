#!/usr/bin/env python3
"""Admin UI test against a running wp-env (npm run env:start), logged in as admin.

Uses the GitHub mock (tests/e2e/mock-github.php) and the fixtures from build-fixtures.py.
Walks through every tab of Settings → RepoUpdater and the "View details" popup.
"""
import html
import http.cookiejar
import json
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

BASE = "http://localhost:8888"
PAGE = BASE + "/wp-admin/options-general.php?page=repoupdater"
TOKEN = "e2e-secret-token"
PRIVATE = "repoupdater-e2e/ru-private-plugin"


def wp(script: str) -> str:
    """Runs a bash snippet with WP-CLI in the cli container."""
    out = subprocess.run(
        ["npx", "--no-install", "wp-env", "run", "cli", "--env-cwd=/var/www/html", "bash", "-c", script],
        check=True, capture_output=True, text=True,
    )
    return out.stdout.strip()


class Browser:
    def __init__(self) -> None:
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))

    def get(self, url: str) -> str:
        with self.opener.open(url) as r:
            return r.read().decode()

    def post(self, url: str, data: dict) -> str:
        body = urllib.parse.urlencode(data).encode()
        with self.opener.open(urllib.request.Request(url, data=body)) as r:
            return r.read().decode()

    def login(self) -> None:
        self.get(BASE + "/wp-login.php")
        page = self.post(BASE + "/wp-login.php", {"log": "admin", "pwd": "password", "testcookie": "1",
                                                  "redirect_to": BASE + "/wp-admin/"})
        check("Dashboard" in page, "logged in")


failures = []


def check(ok: bool, what: str) -> None:
    print(("  ok    " if ok else "  FAIL  ") + what)
    if not ok:
        failures.append(what)


def form_nonce(page: str, action: str) -> str:
    m = re.search(r'name="action" value="' + re.escape(action) + r'">.*?name="_wpnonce" value="([0-9a-f]+)"', page, re.S)
    if not m:
        raise SystemExit(f"no nonce for form {action}")
    return m.group(1)


def link(page: str, action: str, scope: str) -> str:
    for href in re.findall(r'href="([^"]*admin-post\.php[^"]*)"', page):
        url = html.unescape(href)
        q = urllib.parse.parse_qs(urllib.parse.urlparse(url).query)
        if q.get("action") == [action] and q.get("scope", [""]) == [scope]:
            return url
    raise SystemExit(f"no link {action} for {scope!r}")


def notices(page: str) -> str:
    return " | ".join(html.unescape(re.sub(r"<[^>]+>", "", m)) for m in re.findall(r'<div class="notice notice-\w+[^"]*"><p>(.*?)</p></div>', page, re.S))


def main() -> int:
    print("== Preparing site")
    wp(
        "set -e; b=wp-content/repoupdater-e2e/build;"
        "wp plugin is-active repoupdater || wp plugin activate repoupdater;"
        "for s in ru-test-plugin ru-private-plugin; do if wp plugin is-installed $s; then wp plugin deactivate $s --quiet; wp plugin delete $s; fi; done;"
        "wp plugin install $b/ru-test-plugin-1.0.0.zip $b/ru-private-plugin-1.0.0.zip --activate;"
        "if wp theme is-installed ru-test-theme; then wp theme delete ru-test-theme --force; fi;"
        "wp theme install $b/ru-test-theme-1.0.0.zip;"
        "wp eval '\\RepoUpdater\\Plugin::instance()->tokens()->delete( \"" + PRIVATE + "\" );';"
        "wp option delete repoupdater_log repoupdater_settings repoupdater_e2e_log >/dev/null 2>&1 || true;"
        "wp transient delete --all; rm -f wp-content/debug.log"
    )

    b = Browser()
    b.login()

    print("== Overview")
    page = b.get(PAGE)
    check("RU Test Plugin" in page and "RU Private Plugin" in page, "managed plugins are listed")
    check(re.search(r"RU Test Theme</strong> <span class=\"repoupdater-type\">Theme</span>", page) is not None, "managed theme is listed as a theme")
    # WordPress' own background update check (on the first admin page view) may already have checked.
    check("Last check" in page and "Latest release" in page, "status columns are shown")
    page = b.post(BASE + "/wp-admin/admin-post.php", {"action": "repoupdater_check_all", "_wpnonce": form_nonce(page, "repoupdater_check_all")})
    n = notices(page)
    check("RU Test Plugin: version 1.1.0 is available" in n, "check all: public update found")
    check("RU Private Plugin: Repository not found, or it is private and needs a token" in n, "check all: private repo needs a token")
    check("RU Test Theme: version 1.1.0 is available" in n, "check all: theme update found")
    check("Update available" in page, "status column shows the update")

    print("== Tokens")
    page = b.get(PAGE + "&tab=tokens")
    check("No tokens yet" in page, "no tokens at the start")
    page = b.post(BASE + "/wp-admin/admin-post.php", {"action": "repoupdater_save_token", "_wpnonce": form_nonce(page, "repoupdater_save_token"),
                                                      "scope": PRIVATE, "token": "wrong-token", "test": "1"})
    check("The token was not saved: The token is valid, but has no access" in notices(page), "a token without access is refused")
    page = b.post(BASE + "/wp-admin/admin-post.php", {"action": "repoupdater_save_token", "_wpnonce": form_nonce(page, "repoupdater_save_token"),
                                                      "scope": PRIVATE.upper(), "token": TOKEN, "test": "1"})
    check("Token saved for " + PRIVATE + ". The token works and can read " + PRIVATE in notices(page), "a working token is tested and saved")
    check(TOKEN not in page, "the token is never shown")
    check(TOKEN not in wp("wp option get repoupdater_tokens --format=json"), "the token is stored encrypted")
    check(re.search(r"<td>" + re.escape(PRIVATE) + r"</td><td>" + re.escape(PRIVATE) + "</td>", page) is not None, "the private repo uses its token")
    page = b.get(link(page, "repoupdater_test_token", PRIVATE))
    check(PRIVATE + ": The token works" in notices(page), "test a stored token")

    print("== Check one plugin now")
    page = b.get(PAGE)
    check_link = next(html.unescape(h) for h in re.findall(r'href="([^"]*action=repoupdater_check&[^"]*)"', page) if "ru-private-plugin" in html.unescape(h))
    page = b.get(check_link)
    check("RU Private Plugin: version 1.1.0 is available" in notices(page), "the private update is found with the token")
    updates = b.get(BASE + "/wp-admin/update-core.php")
    check("RU Private Plugin" in updates and "RU Test Plugin" in updates, "both plugin updates are on the Updates screen")
    check("RU Test Theme" in updates, "the theme update is on the Updates screen")

    print("== View details popup")
    popup = b.get(BASE + "/wp-admin/plugin-install.php?tab=plugin-information&plugin=ru-test-plugin&section=changelog")
    check("E2E release" in popup and "1.1.0" in popup, "changelog from the release notes")
    check("2.0.0-beta.1" not in popup, "beta not in the stable changelog")
    popup = b.get(BASE + "/wp-admin/plugin-install.php?tab=plugin-information&plugin=ru-test-plugin&section=description")
    check("<strong>only for tests</strong>" in popup, "README rendered as description")
    check("<script>alert('xss')" not in popup, "README script is not executable")

    print("== Themes screen and theme details")
    themes = b.get(BASE + "/wp-admin/themes.php")
    unescaped = themes.replace("\\/", "/")
    check("Updates via GitHub:" in unescaped and "github.com/repoupdater-e2e/ru-test-theme" in unescaped, "theme badge in the details overlay data")
    m = re.search(r'(admin-post\.php\?action=repoupdater_details[^"\\]*)', themes.replace("\\/", "/"))
    check(m is not None, "theme update notice links to the RepoUpdater details page")
    if m:
        details = b.get(BASE + "/wp-admin/" + html.unescape(m.group(1)).replace("&#038;", "&"))
        check("<h2>Changelog</h2>" in details and "E2E release" in details, "details page shows the changelog")
        check("<strong>only for tests</strong>" in details, "details page shows the README")
        check("<script>alert('xss')" not in details, "details page README script is not executable")

    print("== Plugins screen")
    plugins = b.get(BASE + "/wp-admin/plugins.php")
    check("Updates via GitHub:" in plugins and "github.com/repoupdater-e2e/ru-test-plugin" in plugins, "badge with repository link")
    check("options-general.php?page=repoupdater" in plugins, "settings link")

    print("== Settings")
    page = b.get(PAGE + "&tab=settings")
    nonce = re.search(r'name=[\'"]option_page[\'"] value=[\'"]repoupdater[\'"].*?name="_wpnonce" value="([0-9a-f]+)"', page, re.S).group(1)
    page = b.post(BASE + "/wp-admin/options.php", {"option_page": "repoupdater", "action": "update", "_wpnonce": nonce,
                                                   "_wp_http_referer": "/wp-admin/options-general.php?page=repoupdater&tab=settings",
                                                   "repoupdater_settings[cache_ttl_hours]": "500", "repoupdater_settings[debug_log]": "1"})
    check("Settings saved." in page, "settings saved")
    saved = json.loads(wp("wp option get repoupdater_settings --format=json"))
    check(saved == {"cache_ttl_hours": 168, "debug_log": True}, f"settings sanitized (TTL capped at 168): {saved}")

    print("== Log")
    page = b.get(PAGE + "&tab=log")
    check("Token saved." in page and "Checked GitHub: 2 release(s)." in page, "log shows checks and token changes")
    check(TOKEN not in page, "the token is not in the log")
    page = b.post(BASE + "/wp-admin/admin-post.php", {"action": "repoupdater_clear_log", "_wpnonce": form_nonce(page, "repoupdater_clear_log")})
    check("Nothing logged yet." in page, "log cleared")

    print("== Delete token")
    page = b.get(PAGE + "&tab=tokens")
    page = b.get(link(page, "repoupdater_delete_token", PRIVATE))
    check("Token deleted for " + PRIVATE in notices(page) and "No tokens yet" in page, "token deleted")

    print("== Access control")
    anon = Browser()
    try:
        anon.post(BASE + "/wp-admin/admin-post.php", {"action": "repoupdater_save_token", "scope": "", "token": "x"})
        check(False, "anonymous request is rejected")
    except urllib.error.HTTPError as e:
        # WordPress answers 400: there is no admin_post_nopriv_ handler, so ours never runs.
        check(e.code == 400, f"anonymous request is rejected (HTTP {e.code})")
    stored = wp("wp option get repoupdater_tokens --format=json 2>/dev/null || echo none")
    check(stored == "none", "no token was stored by the rejected requests")
    try:
        b.post(BASE + "/wp-admin/admin-post.php", {"action": "repoupdater_save_token", "_wpnonce": "bad", "scope": "", "token": "x"})
        check(False, "a bad nonce is rejected")
    except urllib.error.HTTPError as e:
        check(e.code == 403, "a bad nonce is rejected")

    print("== debug.log")
    log = wp("cat wp-content/debug.log 2>/dev/null || true")
    check(log == "", "debug.log is empty" + ("" if log == "" else ":\n" + log))

    print("== Cleaning up")
    wp("for s in ru-test-plugin ru-private-plugin; do wp plugin deactivate $s --quiet; wp plugin delete $s; done; wp theme delete ru-test-theme;"
       "wp option delete repoupdater_settings repoupdater_e2e_log >/dev/null 2>&1 || true")

    if failures:
        print(f"FAIL: {len(failures)} check(s) failed")
        return 1
    print("OK: the admin UI works.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
