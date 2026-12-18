#!/usr/bin/env python3
"""Builds the E2E fixtures in tests/e2e/build/ for two test plugins:

- ru-test-plugin     (public repo)
- ru-private-plugin  (private repo, needs the token)

Per plugin:
- <slug>-1.0.0.zip      the installed version (folder <slug>/)
- <slug>.zip            release v1.1.0, deliberately with folder <slug>-1.1.0/ so RepoUpdater must rename it
- <slug>-releases.json  the GitHub API answer for repoupdater-e2e/<slug>
"""
import json
import pathlib
import zipfile

BUILD = pathlib.Path(__file__).resolve().parent / "build"
OWNER = "repoupdater-e2e"

MAIN = """<?php
/**
 * Plugin Name: {name}
 * Version:     {version}
 * Update URI:  https://github.com/{owner}/{slug}
 * Requires PHP: 8.1
 *
 * @package RuTestPlugins
 */
"""


def build_zip(path: pathlib.Path, folder: str, slug: str, name: str, version: str) -> None:
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED) as zf:
        zf.writestr(f"{folder}/{slug}.php", MAIN.format(name=name, version=version, owner=OWNER, slug=slug))
        zf.writestr(f"{folder}/readme.txt", f"=== {name} ===\nStable tag: {version}\n")


def build_plugin(slug: str, name: str, asset_id: int) -> None:
    build_zip(BUILD / f"{slug}-1.0.0.zip", slug, slug, name, "1.0.0")
    build_zip(BUILD / f"{slug}.zip", f"{slug}-1.1.0", slug, name, "1.1.0")

    base = f"https://github.com/{OWNER}/{slug}"
    api = f"https://api.github.com/repos/{OWNER}/{slug}"
    releases = [
        {
            "tag_name": "v2.0.0-beta.1",
            "draft": False,
            "prerelease": True,
            "html_url": f"{base}/releases/tag/v2.0.0-beta.1",
            "body": "Beta, must not be offered on the stable channel.",
            "published_at": "2026-12-15T10:00:00Z",
            "assets": [{"id": asset_id + 1, "name": f"{slug}.zip", "size": 1,
                        "url": f"{api}/releases/assets/{asset_id + 1}",
                        "browser_download_url": f"{base}/releases/download/v2.0.0-beta.1/{slug}.zip"}],
        },
        {
            "tag_name": "v1.1.0",
            "draft": False,
            "prerelease": False,
            "html_url": f"{base}/releases/tag/v1.1.0",
            "body": "## 1.1.0\n- E2E release.",
            "published_at": "2026-12-10T10:00:00Z",
            "assets": [{"id": asset_id, "name": f"{slug}.zip", "size": (BUILD / f"{slug}.zip").stat().st_size,
                        "url": f"{api}/releases/assets/{asset_id}",
                        "browser_download_url": f"{base}/releases/download/v1.1.0/{slug}.zip"}],
        },
    ]
    (BUILD / f"{slug}-releases.json").write_text(json.dumps(releases, indent=2))


def main() -> None:
    BUILD.mkdir(exist_ok=True)
    for old in BUILD.iterdir():
        old.unlink()
    build_plugin("ru-test-plugin", "RU Test Plugin", 100)
    build_plugin("ru-private-plugin", "RU Private Plugin", 200)
    print(f"Fixtures written to {BUILD}")


if __name__ == "__main__":
    main()
