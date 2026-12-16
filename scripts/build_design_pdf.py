"""Build docs/SYSTEM_DESIGN.pdf from the Markdown, using the pre-rendered diagram PNGs.

Needs: pip install markdown, and Google Chrome/Chromium on PATH.
Re-render diagrams first if they changed:
    npx -p @mermaid-js/mermaid-cli mmdc -i <diagram>.mmd -o docs/diagrams/<name>.png -s 2
"""

import re
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

import markdown

DOCS = Path(__file__).resolve().parent.parent / "docs"
DIAGRAMS = sorted((DOCS / "diagrams").glob("*.png"))

CSS = """
body { font: 10.5pt/1.5 -apple-system, 'Segoe UI', Helvetica, Arial, sans-serif; color: #1d2330;
       max-width: 900px; margin: 0 auto; }
h1 { font-size: 22pt; margin-bottom: 4px; } h2 { border-bottom: 1px solid #ddd; padding-bottom: 4px;
       margin-top: 28px; page-break-after: avoid; } h3 { page-break-after: avoid; }
table { border-collapse: collapse; width: 100%; margin: 10px 0; font-size: 9.5pt;
        page-break-inside: avoid; }
th, td { border: 1px solid #d8dce3; padding: 5px 8px; vertical-align: top; text-align: left; }
th { background: #f4f6f9; }
code { background: #f2f4f7; padding: 1px 4px; border-radius: 3px; font-size: 9pt; }
pre { background: #f6f8fa; padding: 10px; overflow-x: auto; }
img { max-width: 100%; display: block; margin: 12px auto; page-break-inside: avoid; }
blockquote { border-left: 3px solid #c9d2e0; margin: 0; padding-left: 12px; color: #555; }
@page { size: A4; margin: 16mm 14mm; }
"""


def main() -> None:
    text = (DOCS / "SYSTEM_DESIGN.md").read_text()
    blocks = re.findall(r"```mermaid\n.*?```", text, re.S)
    if len(blocks) != len(DIAGRAMS):
        sys.exit(f"{len(blocks)} mermaid blocks but {len(DIAGRAMS)} PNGs in docs/diagrams")
    for block, png in zip(blocks, DIAGRAMS, strict=True):
        text = text.replace(block, f"![{png.stem}]({png.resolve().as_uri()})", 1)
    html = markdown.markdown(text, extensions=["tables", "fenced_code"])
    chrome = next(
        (c for c in ("google-chrome", "chromium", "chromium-browser") if shutil.which(c)), None
    )
    if not chrome:
        sys.exit("Chrome/Chromium not found")
    with tempfile.TemporaryDirectory() as tmp:
        page = Path(tmp) / "design.html"
        page.write_text(f"<!doctype html><meta charset=utf-8><style>{CSS}</style>{html}")
        out = DOCS / "SYSTEM_DESIGN.pdf"
        subprocess.run(
            [
                chrome,
                "--headless=new",
                "--no-sandbox",
                "--disable-gpu",
                "--no-pdf-header-footer",
                f"--print-to-pdf={out}",
                page.as_uri(),
            ],
            check=True,
            capture_output=True,
        )
    print(f"wrote {out}")


if __name__ == "__main__":
    main()
