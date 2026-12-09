# The plugin is renamed Kntnt AI Ready

The plugin was called Kntnt AI Visibility. Kntnt is planning a separate product that measures AI visibility, and "AI visibility tool" is the market's name for that category of measurement tool. The name Kntnt AI Visibility belongs to that product, which will later take over the `Kntnt/kntnt-ai-visibility` repository. This plugin measures nothing: it makes a site ready for AI agents to find and read, through Markdown alternates, `llms.txt` and `llms-full.txt`, Link headers and content signals. Kntnt AI Ready says what it does and leaves the old name free.

## Decision

Every identifier derived from the old name changes, with no aliases:

- Plugin name **Kntnt AI Ready**; settings page **Settings → AI Ready**.
- Slug, plugin directory and text domain `kntnt-ai-ready`; main file `kntnt-ai-ready.php`; translation template `languages/kntnt-ai-ready.pot`; release asset `kntnt-ai-ready.zip`, whose single top-level directory is `kntnt-ai-ready/`.
- PHP namespace `Kntnt\Ai_Ready`; Composer package `kntnt/kntnt-ai-ready`.
- Prefix `kntnt_ai_ready` for options, transients and hooks: the settings option `kntnt_ai_ready`, the cache-version option `kntnt_ai_ready_cache_version`, the update-check transient `kntnt_ai_ready_update_check` and every public hook `kntnt_ai_ready_*`.
- Cache directory `wp-content/uploads/kntnt-ai-ready-cache/`; lock directory and lock files `kntnt-ai-ready-…` in the system temporary directory.
- The identifiers that abbreviated the old name as `aiv` use the full new name: the llms.txt query var `kntnt_aiv_llms` becomes `kntnt_ai_ready_llms`, and the lock-file prefix `kntnt-aiv-` becomes `kntnt-ai-ready-`. The abbreviation would otherwise collide with the other product.
- GitHub repository `Kntnt/kntnt-ai-ready`. Every link in the code and documentation points there, including the link references of released changelog sections, because the old repository name will belong to the other product.

Nothing is migrated, deprecated or aliased. The plugin is pre-1.0 and makes no backwards-compatibility commitments, and it runs on four sites, which are switched over by hand. Migration code would outlive its single use and keep the old identifiers in the code base.

## Consequences

- An installed Kntnt AI Visibility is not updated in place: it is deactivated and deleted, and Kntnt AI Ready is installed and activated in its place. Deleting it through the admin runs its `uninstall.php`, which removes its two options and its cache directory but leaves its update-check transient and its lock files in the system temporary directory.
- Settings are not carried over. A site that changed the defaults re-enters them under **Settings → AI Ready**.
- Site code that uses a `kntnt_ai_visibility_*` hook must switch to the matching `kntnt_ai_ready_*` hook; the old hooks no longer fire. Web-server rules that serve cached Markdown from `kntnt-ai-visibility-cache/` must point at `kntnt-ai-ready-cache/`.
- While GitHub redirects `Kntnt/kntnt-ai-visibility` to the renamed repository, an installed Kntnt AI Visibility finds the renamed repository's releases and offers the newest one as an update. WordPress then installs it into `kntnt-ai-ready/` and deletes the old directory, but through the normal update screens it leaves the new plugin inactive. The old `uninstall.php` never runs on that path, so the `kntnt_ai_visibility` and `kntnt_ai_visibility_cache_version` options and `wp-content/uploads/kntnt-ai-visibility-cache/` stay behind. Replacing the plugin by hand avoids that path. Once the other product owns the old repository name, an old install would be offered that product's releases instead, so no old install should remain by then.
- The new name is close to `aiready`, an llms.txt generator in the Charter's list of competitors (wordpress.org slug `aiready-llms-txt-generator`, about ten active installs in December 2026). The `Kntnt` prefix in the name, slug and namespace keeps the two apart.
