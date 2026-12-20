#!/usr/bin/env python3
"""Builds the E2E fixtures in tests/e2e/build/ for the test plugins and a test theme:

- ru-test-plugin     (public repo, with info.json and .sha256)
- ru-private-plugin  (private repo, needs the token; with info.json and .sha256)
- ru-beta-plugin     (public repo, "Update Channel: beta")
- ru-bad-plugin      (public repo, the .sha256 does not match the zip)
- ru-test-theme      (public repo, a theme, without info.json and .sha256)

Per package:
- <slug>-1.0.0.zip      the installed version (folder <slug>/)
- <slug>-releases.json  the GitHub API answer for repoupdater-e2e/<slug>: v1.1.0 and the pre-release v2.0.0-beta.1
- asset-<id>            the release assets; the zips deliberately have a folder <slug>-<version>/ so RepoUpdater must rename it

With "self-update <1.0.0 dist> <1.0.1 dist>" as arguments: fixtures for muisit/repoupdater itself, from the output
of bin/build-release.sh.
"""
import hashlib
import json
import pathlib
import shutil
import sys
import zipfile

BUILD = pathlib.Path(__file__).resolve().parent / "build"
OWNER = "repoupdater-e2e"

MAIN = """<?php
/**
 * Plugin Name: {name}
 * Version:     {version}
 * Update URI:  https://github.com/{owner}/{slug}
 * Requires PHP: 8.1
{extra} *
 * @package RuTestPlugins
 */
"""


STYLE = """/*
Theme Name:   {name}
Version:      {version}
Update URI:   https://github.com/{owner}/{slug}
Requires PHP: 8.1
Description:  RepoUpdater E2E test theme.
*/
"""

THEME_INDEX = """<?php
/**
 * RU Test Theme.
 *
 * @package RuTestTheme
 */
?><!DOCTYPE html><html><head><?php wp_head(); ?></head><body><?php bloginfo( 'name' ); wp_footer(); ?></body></html>
"""


def build_zip(path: pathlib.Path, folder: str, slug: str, name: str, version: str, theme: bool = False, extra: str = "") -> None:
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED) as zf:
        if theme:
            zf.writestr(f"{folder}/style.css", STYLE.format(name=name, version=version, owner=OWNER, slug=slug))
            zf.writestr(f"{folder}/index.php", THEME_INDEX)
        else:
            zf.writestr(f"{folder}/{slug}.php", MAIN.format(name=name, version=version, owner=OWNER, slug=slug, extra=extra))
            zf.writestr(f"{folder}/readme.txt", f"=== {name} ===\nStable tag: {version}\n")


def release(repo: str, version: str, body: str, date: str, assets: list[tuple[int, str, pathlib.Path]]) -> dict:
    """One release in GitHub API format; assets are (id, name, file)."""
    base = f"https://github.com/{repo}"
    return {
        "tag_name": f"v{version}",
        "draft": False,
        "prerelease": "-" in version,
        "html_url": f"{base}/releases/tag/v{version}",
        "body": body,
        "published_at": date,
        "assets": [{"id": id_, "name": name, "size": file.stat().st_size,
                    "url": f"https://api.github.com/repos/{repo}/releases/assets/{id_}",
                    "browser_download_url": f"{base}/releases/download/v{version}/{name}"} for id_, name, file in assets],
    }


def build_assets(first_id: int, slug: str, name: str, version: str, theme: bool, extra: str, metadata: bool, bad_hash: bool) -> list:
    path = BUILD / f"asset-{first_id}"
    build_zip(path, f"{slug}-{version}", slug, name, version, theme, extra)
    assets = [(first_id, f"{slug}.zip", path)]
    if metadata:
        digest = hashlib.sha256(b"another file" if bad_hash else path.read_bytes()).hexdigest()
        info = {"requires": "6.2", "requires_php": "8.1", "tested": "7.2"}
        if not bad_hash:
            info["sha256"] = digest
        for offset, (file, text) in enumerate([("info.json", json.dumps(info)), (f"{slug}.zip.sha256", f"{digest}  {slug}.zip\n")], 1):
            path = BUILD / f"asset-{first_id + offset}"
            path.write_text(text)
            assets.append((first_id + offset, file, path))
    return assets


def build_plugin(slug: str, name: str, asset_id: int, theme: bool = False, extra: str = "", metadata: bool = True, bad_hash: bool = False) -> None:
    build_zip(BUILD / f"{slug}-1.0.0.zip", slug, slug, name, "1.0.0", theme, extra)
    repo = f"{OWNER}/{slug}"
    releases = [
        release(repo, "2.0.0-beta.1", "Beta, must not be offered on the stable channel.", "2026-12-15T10:00:00Z",
                build_assets(asset_id + 10, slug, name, "2.0.0-beta.1", theme, extra, metadata, bad_hash)),
        release(repo, "1.1.0", "## 1.1.0\n- E2E release.", "2026-12-10T10:00:00Z",
                build_assets(asset_id, slug, name, "1.1.0", theme, extra, metadata, bad_hash)),
    ]
    (BUILD / f"{slug}-releases.json").write_text(json.dumps(releases, indent=2))


def build_self_update(old: pathlib.Path, new: pathlib.Path) -> None:
    """RepoUpdater's own release files, as built by bin/build-release.sh."""
    shutil.copy(old / "repoupdater.zip", BUILD / "repoupdater-installed.zip")
    assets = []
    for id_, name in enumerate(["repoupdater.zip", "info.json", "repoupdater.zip.sha256"], 900):
        path = BUILD / f"asset-{id_}"
        shutil.copy(new / name, path)
        assets.append((id_, name, path))
    version = json.loads((new / "info.json").read_text())["version"]
    releases = [release("muisit/repoupdater", version, "Self-update test.", "2026-12-16T10:00:00Z", assets)]
    (BUILD / "repoupdater-releases.json").write_text(json.dumps(releases, indent=2))


def main() -> None:
    BUILD.mkdir(exist_ok=True)
    if sys.argv[1:2] == ["self-update"]:
        build_self_update(pathlib.Path(sys.argv[2]), pathlib.Path(sys.argv[3]))
    else:
        for old in BUILD.iterdir():
            old.unlink()
        build_plugin("ru-test-plugin", "RU Test Plugin", 100)
        build_plugin("ru-private-plugin", "RU Private Plugin", 200)
        build_plugin("ru-test-theme", "RU Test Theme", 300, theme=True, metadata=False)
        build_plugin("ru-beta-plugin", "RU Beta Plugin", 400, extra=" * Update Channel: beta\n")
        build_plugin("ru-bad-plugin", "RU Bad Plugin", 500, bad_hash=True)
    print(f"Fixtures written to {BUILD}")


if __name__ == "__main__":
    main()
