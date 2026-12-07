# MapLibre GL JS assets

The map UI is pinned to MapLibre GL JS **6.20.0**. Runtime requests must remain same-origin; do not replace these paths with a CDN.

Run from the repository root:

```bash
bash scripts/vendor-maplibre.sh
# Windows PowerShell 7+
pwsh -File .\\scripts\\vendor-maplibre.ps1
```

The script uses npm only as a build-time acquisition tool, copies the ESM bundle, worker and CSS and license into this directory, and writes SHA-256 checksums. The worker must remain beside the ESM bundle. The app does not need npm, Node.js or internet access at runtime.

Until the script has been run and the resulting files have been deployed, the map UI will show an asset-load error. No third-party tiles, fonts, glyphs or styles are fetched from the internet. The UI enables Persian text labels when the local Noto Sans Arabic files are installed; it does not fetch glyphs or fonts from a public host.


## Persian label fonts

Noto Sans Arabic is pinned to Fontsource package 5.3.0 under SIL OFL-1.1. Run `bash scripts/vendor-map-fonts.sh` or `pwsh -File .\\scripts\\vendor-map-fonts.ps1` to copy Arabic and Latin 400/700 WOFF2 subsets and the license into `assets/fonts/`. MapLibre GL JS 6.7+ uses local `font-faces`; the map style adds Persian labels only when all four local font files exist. No glyph CDN or RTL plugin is used.
