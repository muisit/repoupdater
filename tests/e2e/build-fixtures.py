#!/usr/bin/env python3
"""Builds the E2E fixtures in tests/e2e/build/:

- ru-test-plugin-1.0.0.zip  the installed version (folder ru-test-plugin/)
- ru-test-plugin.zip        release v1.1.0, deliberately with folder ru-test-plugin-1.1.0/
                            so RepoUpdater has to rename it
- releases.json             the GitHub API answer for repoupdater-e2e/ru-test-plugin
"""
import json
import pathlib
import zipfile

BUILD = pathlib.Path(__file__).resolve().parent / "build"
REPO = "repoupdater-e2e/ru-test-plugin"

MAIN = """<?php
/**
 * Plugin Name: RU Test Plugin
 * Version:     {version}
 * Update URI:  https://github.com/{repo}
 * Requires PHP: 8.1
 *
 * @package RuTestPlugin
 */

add_action( 'init', static function () {{ update_option( 'ru_test_plugin_loaded_version', '{version}' ); }} );
"""


def build_zip(path: pathlib.Path, folder: str, version: str) -> None:
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED) as zf:
        zf.writestr(f"{folder}/ru-test-plugin.php", MAIN.format(version=version, repo=REPO))
        zf.writestr(f"{folder}/readme.txt", f"=== RU Test Plugin ===\nStable tag: {version}\n")


def main() -> None:
    BUILD.mkdir(exist_ok=True)
    build_zip(BUILD / "ru-test-plugin-1.0.0.zip", "ru-test-plugin", "1.0.0")
    build_zip(BUILD / "ru-test-plugin.zip", "ru-test-plugin-1.1.0", "1.1.0")

    base = f"https://github.com/{REPO}"
    releases = [
        {
            "tag_name": "v2.0.0-beta.1",
            "draft": False,
            "prerelease": True,
            "html_url": f"{base}/releases/tag/v2.0.0-beta.1",
            "body": "Beta, must not be offered on the stable channel.",
            "published_at": "2026-12-15T10:00:00Z",
            "assets": [{"id": 3, "name": "ru-test-plugin.zip", "size": 1,
                        "url": f"https://api.github.com/repos/{REPO}/releases/assets/3",
                        "browser_download_url": f"{base}/releases/download/v2.0.0-beta.1/missing.zip"}],
        },
        {
            "tag_name": "v1.1.0",
            "draft": False,
            "prerelease": False,
            "html_url": f"{base}/releases/tag/v1.1.0",
            "body": "## 1.1.0\n- E2E release.",
            "published_at": "2026-12-10T10:00:00Z",
            "assets": [{"id": 2, "name": "ru-test-plugin.zip", "size": (BUILD / "ru-test-plugin.zip").stat().st_size,
                        "url": f"https://api.github.com/repos/{REPO}/releases/assets/2",
                        "browser_download_url": f"{base}/releases/download/v1.1.0/ru-test-plugin.zip"}],
        },
    ]
    (BUILD / "releases.json").write_text(json.dumps(releases, indent=2))
    print(f"Fixtures written to {BUILD}")


if __name__ == "__main__":
    main()
