# PLAN — RepoUpdater

Een WordPress-plugin (doel: WordPress 7.2) waarmee eigen plugins en thema's worden bijgewerkt vanuit publieke of private GitHub-repositories in plaats van via wordpress.org.

> Status: vastgesteld (v3). Alle besluiten staan in §12. Fase 0 t/m 5 zijn geïmplementeerd; alleen het publiceren van v1.0.0 en v1.0.1 (§11, fase 5) staat nog open.

---

## 1. Doel en afbakening

**Doel**
- Eigen plugins en thema's verschijnen in het standaard WordPress-updatescherm, met versie, changelog en de knop "Nu bijwerken".
- Bron: GitHub-releases, publiek of privé (met een token).
- Werkt met het bestaande WordPress-update-mechanisme: handmatige updates, auto-updates, bulk-updates en WP-CLI.

**Wat we níet bouwen**
- Geen andere Git-hosts dan github.com, en ook geen GitHub Enterprise Server. De code krijgt wel een provider-interface, zodat GitLab of Gitea later toe te voegen is.
- Geen installatie vanuit de broncode van een repo (zipball), tags of branches. **Alleen release-assets (zip)**.
- Geen handmatige koppeling via de admin. Koppelen gebeurt **alleen via de header `Update URI:`**.
- Geen multisite-ondersteuning. Activeren op multisite blijft mogelijk, maar de plugin toont dan een admin-melding dat multisite niet ondersteund wordt.
- Geen eigen updateserver of licentiesysteem.
- Geen publicatie op wordpress.org. Daardoor mogen we vrij inhaken op het updatemechanisme, ook voor onszelf.

---

## 2. Hoe het werkt

WordPress kent sinds 5.8 de header `Update URI` voor plugins, en sinds 6.1 ook voor thema's. Daarbij horen de filters `update_plugins_{$hostname}` en `update_themes_{$hostname}`.

```
Header:  Update URI: https://github.com/<owner>/<repo>
                                   │
WP update-check ──► filter update_plugins_github.com / update_themes_github.com
                                   │
                    RepoUpdater ──► GitHub API: laatste release
                                   │      └─ zoek de zip-asset op naam
                                   ▼
          { version, package, url, tested, requires, requires_php, … }
                                   │
     WP toont update ──► download via upgrader_pre_download (met token)
                                   │
           upgrader_source_selection: map controleren/hernoemen ──► installatie
```

**Header in de eigen plugin of het eigen thema**

```
Update URI: https://github.com/<owner>/<repo>
```

Bij een plugin staat dit in de hoofdheader van het pluginbestand, bij een thema in `style.css`.

**Optionele extra headers**

| Header | Betekenis | Standaard |
|---|---|---|
| `Release Asset:` | Patroon voor de bestandsnaam van de zip-asset | `<slug>.zip`, anders de enige `.zip` in de release |
| `Update Channel:` | `stable` of `beta`. Bij `beta` tellen pre-releases mee | `stable` |

De headers worden ingelezen via de filters `extra_plugin_headers` en `extra_theme_headers`.

---

## 3. GitHub-integratie

**Versiebepaling**
- We vragen de releases op via `GET /repos/{owner}/{repo}/releases`. Bij `stable` kan dat ook via `/releases/latest`.
- Drafts negeren we. Pre-releases tellen alleen mee bij het kanaal `beta`.
- Het versienummer halen we uit `tag_name`, met de `v`-prefix eraf. Vergelijken doen we met `version_compare()`.
- Een release zonder passende zip-asset slaan we over, met een melding in het log.

**Metadata (optioneel, aanbevolen):** de release kan naast de zip een `info.json` als asset hebben, met daarin:
- `requires`
- `requires_php`
- `tested`
- `sha256`

Ontbreekt die, dan lezen we de headers `Requires at least`, `Requires PHP` en `Tested up to` uit het bestaande, geïnstalleerde bestand. We halen de zip niet vooraf binnen om die uit te lezen.

**Changelog en details:**
- De `body` van de release (Markdown) wordt de changelog.
- De `README.md` van de repo wordt de beschrijving.
- Beide worden met Parsedown (safe mode aan) naar HTML omgezet en gaan daarna door `wp_kses_post`.

**Mogelijke latere uitbreiding:** de interface `ProviderInterface` houden we klein: `getLatestRelease()`, `getInfo()` en `download()`. Een tweede host is dan alleen een extra klasse.

---

## 4. Authenticatie en private repos

- Er is één token voor github.com, met optioneel een token per owner of per repo dat het algemene token overschrijft.
  - Een *fine-grained personal access token* met **Contents: read-only** is voldoende.
- Tokens kunnen op twee plekken staan:
  1. een constante in `wp-config.php`: `define('REPOUPDATER_GITHUB_TOKEN', '…');`. Per owner of repo kan dat ook met `REPOUPDATER_TOKENS` als array van `owner` of `owner/repo` → token.
  2. de database (option `repoupdater_tokens`, niet autoloaded), versleuteld met XChaCha20-Poly1305 (sodium AEAD) met de scope als *associated data*, zodat een versleuteld token niet naar een andere repo verplaatst kan worden. De sleutel komt uit de constante `REPOUPDATER_KEY` of wordt afgeleid van `AUTH_KEY` en `SECURE_AUTH_SALT`. Veranderen die salts, dan is het token onleesbaar en moet het opnieuw worden ingevoerd.
- Volgorde: de meest specifieke scope wint (`owner/repo`, dan `owner`, dan algemeen). Binnen één scope gaat de constante vóór de database.
- In de UI zijn tokens alleen te schrijven: er wordt "ingesteld ✓" getoond, nooit de waarde zelf.
- **Download met auth:** in `upgrader_pre_download` doen we de download zelf:
  1. `GET https://api.github.com/repos/{o}/{r}/releases/assets/{id}` met `Accept: application/octet-stream` en `Authorization: Bearer …`, **zonder automatisch redirects te volgen**.
  2. De 302 naar `objects.githubusercontent.com` volgen we **zonder** `Authorization`-header.
  3. De download gaat naar een tijdelijk bestand via `wp_tempnam()`, en dat pad geven we terug aan de upgrader.
  - Elke redirect volgen we zelf (maximaal 5, alleen HTTPS). Per stap geldt: alleen een request naar exact `api.github.com` krijgt het token.
- Voor publieke repos zonder token werkt dezelfde route, maar dan zonder header. De limiet is dan 60 requests per uur.

---

## 5. Installatie-details

- **Mapnaam:** de zip moet als map de juiste slug bevatten, zoals `my-plugin/` of `my-theme/`. In `upgrader_source_selection` controleren we dat:
  - Klopt de mapnaam niet, maar is er één topmap, dan hernoemen we die naar de slug.
  - Staan de bestanden direct in de root van de zip, dan maken we de map aan.
  - Elk ander geval is een duidelijke `WP_Error`.
- **Controle vóór de installatie:**
  - Bij een plugin moet het hoofdbestand bestaan. Bij een thema moet `style.css` bestaan.
  - Het `Version:` in de nieuwe bestanden moet gelijk zijn aan de releaseversie. Wijkt dat af, dan geven we een waarschuwing, geen fout.
- **Integriteit:** staat er een `sha256` in `info.json` of is er een asset `<zip>.sha256`, dan verifiëren we die. Staan ze er allebei, dan moeten ze allebei kloppen. Bij een mismatch, of als de controlesom niet te lezen is, breken we de installatie af.
- **Na de update:** de update in het log zetten en de hook `repoupdater/updated` afvuren. De releasecache blijft staan: die is na een update nog steeds juist, en leegmaken zou alleen een extra request (zonder ETag) kosten.

---

## 6. Caching en rate limits

- Releasegegevens worden per repo als transient opgeslagen. De standaard-TTL is 6 uur en is instelbaar.
- We gebruiken een `ETag` met `If-None-Match`. Een 304-antwoord telt niet mee voor de rate limit van GitHub.
- Bij een 403 of 429 respecteren we `X-RateLimit-Reset` en `Retry-After`, en slaan we checks over tot de reset-tijd.
- Er komt een knop "Nu controleren" per item en voor alles, die de cache omzeilt.
- **Fouten mogen de admin nooit breken.** Bij een time-out of fout geven we "geen update" terug, en de laatste fout per repo tonen we in het overzicht. De time-out van een request is 10 seconden.

---

## 7. Admin-UI (klassieke Settings API)

Er komt één pagina onder **Instellingen → RepoUpdater**, met tabbladen:

1. **Overzicht:** een tabel met alle plugins en thema's die een GitHub-`Update URI` hebben. Kolommen:
   - type (plugin of thema)
   - repo
   - geïnstalleerde versie
   - laatste versie
   - kanaal
   - laatste check
   - status of fout
   - actie "Nu controleren"
2. **Tokens:** het algemene GitHub-token, plus tokens per owner of repo (invoeren, vervangen, verwijderen). Het tabblad toont ook of een token uit `wp-config.php` komt; in dat geval is het hier niet te bewerken. Met de knop "Test token" roepen we `GET /rate_limit` aan om het token te controleren.
3. **Instellingen:** de cache-TTL en het debug-log aan of uit.
4. **Log:** de laatste 50 checks, downloads en fouten. We houden die bij als een ring buffer in een option met autoload uit.

Overige punten:
- Het popupvenster "Details bekijken" vullen we voor plugins via het filter `plugins_api` en voor thema's via `themes_api`.
- Op de plugin- en themalijst komt per beheerde plugin of thema een kleine aanduiding "via GitHub", met een link naar de repo.

---

## 8. Integraties

- **Auto-updates:** dit werkt vanzelf met de standaard auto-update-toggles van WordPress (`auto_update_plugin` en `auto_update_theme`). Er komt geen eigen instelling.
- **WP-CLI:**
  - `wp repoupdater list`
  - `wp repoupdater check [<slug>] [--force]`
  - `wp repoupdater token set [--repo=<owner/repo>]` (leest de waarde van STDIN)
  - `wp repoupdater token test`
  - Daarnaast werken `wp plugin update` en `wp theme update` gewoon via de standaard-hooks.
- **Hooks en filters voor ontwikkelaars:**
  - `repoupdater/release`: release-data aanpassen
  - `repoupdater/cache_ttl`: hoe lang releasegegevens als vers gelden (standaard 6 uur)
  - `repoupdater/asset_pattern`
  - `repoupdater/http_args`
  - `repoupdater/updated`

---

## 9. Beveiliging

- Alle acties vereisen een capability (`update_plugins` of `update_themes`; voor de instellingen `manage_options`) en een nonce.
- Tokens worden nooit gelogd, nooit naar HTML gerenderd en nooit naar een andere host dan `api.github.com` gestuurd.
- We accepteren alleen `Update URI`-waarden in de vorm `https://github.com/<owner>/<repo>`. Elke andere waarde negeren we, zodat WordPress' eigen gedrag blijft gelden.
- Alle externe content (README, release-notes) gaat door `wp_kses_post`.
- Bij het hernoemen en uitpakken valideren we de paden, zodat een zip-slip-aanval geen kans krijgt.
- RepoUpdater werkt zichzelf bij via hetzelfde mechanisme. Zijn eigen header is `Update URI: https://github.com/<owner>/repoupdater`.

---

## 10. Technische opzet

- **PHP en WordPress:** minimaal PHP 8.1, met `declare(strict_types=1)`. De header `Requires at least` wordt 6.1, omdat thema's pas vanaf die versie `Update URI` kennen. We testen op 7.2.
- **Code:** namespace `RepoUpdater\` en PSR-4 autoloading via Composer.
  - Enige runtime-dependency: `erusev/parsedown`.
  - Die scopen we met Strauss naar de namespace `RepoUpdater\Vendor\`, zodat hij niet botst met een andere plugin die ook Parsedown meelevert.
- **Mapstructuur:**
  ```
  repoupdater/
  ├── repoupdater.php              # hoofdbestand met de plugin-headers en de multisite-melding
  ├── uninstall.php                # opties, transients en tokens opruimen
  ├── src/
  │   ├── Plugin.php               # bootstrap en registratie van hooks
  │   ├── Package/
  │   │   ├── Package.php          # value object: type, slug, file, version, repo, channel, assetPattern
  │   │   └── PackageRegistry.php  # verzamelt plugins en thema's met een GitHub-Update-URI
  │   ├── Updater/
  │   │   ├── UpdateChecker.php    # update_plugins_github.com + update_themes_github.com
  │   │   ├── InfoProvider.php     # plugins_api + themes_api
  │   │   ├── Downloader.php       # upgrader_pre_download (auth, redirect zonder token)
  │   │   └── SourceFixer.php      # upgrader_source_selection + validatie + sha256
  │   ├── GitHub/
  │   │   ├── ProviderInterface.php
  │   │   ├── GitHubProvider.php   # releases, assets, readme
  │   │   └── Release.php          # value object
  │   ├── Http/Client.php          # wrapper om wp_remote_*: ETag, rate limits, fouten
  │   ├── Storage/
  │   │   ├── Settings.php
  │   │   ├── TokenVault.php       # wp-config-constanten → db (sodium)
  │   │   ├── Cache.php
  │   │   └── Log.php
  │   ├── Admin/
  │   │   ├── SettingsPage.php     # Settings API, tabbladen
  │   │   ├── OverviewTable.php    # WP_List_Table
  │   │   └── ListBadges.php
  │   └── Cli/Command.php
  ├── languages/                   # .pot + nl_NL
  └── tests/
      ├── Unit/                    # met gemockte HTTP en GitHub-fixtures (JSON)
      └── Integration/             # via wp-env
  ```
- **Kwaliteit:**
  - PHPCS met de WordPress Coding Standards
  - PHPStan (level 8, met `szepeviktor/phpstan-wordpress`)
  - PHPUnit
- **CI (GitHub Actions):**
  - Bij een push of PR: lint, PHPStan en de tests.
  - Bij een tag `v*`: een zip bouwen (`repoupdater/` met `vendor/` en zonder dev-bestanden), plus `info.json` en `.sha256`, en die als assets uploaden naar de GitHub-release.
  - Deze workflow dient meteen als **sjabloon voor je andere plugins en thema's**.

---

## 11. Fasering

| Fase | Inhoud | Klaar als… |
|---|---|---|
| **0. Skeleton** | Bootstrap, Composer, PHPCS/PHPStan/PHPUnit, wp-env, CI-lint | Een lege plugin activeert zonder notices op WordPress 7.2 |
| **1. MVP: publieke plugin** | PackageRegistry, GitHubProvider (releases en asset), UpdateChecker, SourceFixer, cache | Een testplugin op een publieke repo update via het updatescherm |
| **2. Private repos** | TokenVault (wp-config en sodium), Downloader met veilige afhandeling van redirects | Een private repo update, en de token lekt aantoonbaar niet naar `objects.githubusercontent.com` |
| **3. Admin-UI** | Instellingenpagina, overzicht, tokens, log, "Nu controleren", popupvenster via `plugins_api` | Alles is via de UI te beheren |
| **4. Thema's** | `update_themes_github.com`, `themes_api`, SourceFixer voor thema's | Een testthema update via het updatescherm |
| **5. Afronding** | Beta-kanaal, `info.json` en sha256, WP-CLI, i18n (nl_NL), release-workflow-sjabloon, README | v1.0.0 getagd, en RepoUpdater werkt zichzelf bij naar v1.0.1 |

---

## 12. Besluiten

| # | Onderwerp | Besluit |
|---|---|---|
| 1 | Hosts | Alleen github.com, geen GitHub Enterprise Server. Een provider-interface houdt uitbreiding open. |
| 2 | Pakketvorm | Alleen een zip-asset in de GitHub-release. Geen zipball, tags of branches. |
| 3 | Koppeling | Alleen via de header `Update URI:`. Geen handmatige koppeling. |
| 4 | Multisite | Niet ondersteund. Activeren blijft mogelijk, met een admin-melding als waarschuwing. |
| 5 | Thema's | Wel ondersteund, in fase 4. |
| 6 | PHP | Minimaal 8.1. |
| 7 | Admin-UI | Klassieke Settings API. |
| 8 | Naam en slug | `repoupdater`, definitief. |
| 9 | Distributie | Nooit op wordpress.org. Zelf-update via GitHub is toegestaan. |
| 10 | Markdown | Parsedown, gescoped met Strauss. |

## 13. Nog open

Geen. Het plan is klaar om met fase 0 te beginnen.
