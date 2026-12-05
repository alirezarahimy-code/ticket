# Local map fonts

The offline map uses Fontsource Noto Sans Arabic **5.3.0** under SIL Open Font License 1.1.

Run from the repository root:

```bash
bash scripts/vendor-map-fonts.sh
# Windows PowerShell 7+
pwsh -File .\\scripts\\vendor-map-fonts.ps1
```

The scripts copy Arabic and Latin subsets at weights 400 and 700, the OFL license, and SHA-256 checksums. No browser request is made to Fontsource or any other public host. Keep the four WOFF2 files and OFL license in the release package.
