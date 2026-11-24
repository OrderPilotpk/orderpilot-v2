"""Mechanical colour migration onto the design tokens (see docs/design/TOKEN_MIGRATION.md).

    python -I scripts/migrate-tokens.py --dry-run src/features/orders      # list what would change
    python -I scripts/migrate-tokens.py src/features/orders/OrdersKanban.tsx

Only plain colour classes are rewritten (text/bg/border/ring/divide of gray, slate, green, red, amber, and the brand hex values). It never
touches layout, radius, shadow or copy, and it skips test files. Review the diff: the blue/indigo/violet/purple families are NOT
rewritten on purpose, because the right token depends on what the colour means there (neutral, or the accent).
"""
import pathlib
import re
import sys

RULES = [
    (r"\b(text)-(?:slate|gray|zinc|neutral)-(?:900|800|700)\b", r"\1-ink"),
    (r"\b(hover:text)-(?:slate|gray|zinc|neutral)-(?:900|800|700)\b", r"\1-ink"),
    (r"\b(text)-(?:slate|gray|zinc|neutral)-(?:600|500)\b", r"\1-ink-muted"),
    (r"\b(hover:text)-(?:slate|gray|zinc|neutral)-(?:600|500)\b", r"\1-ink-muted"),
    (r"\b(text|placeholder)-(?:slate|gray|zinc|neutral)-(?:400|300)\b", r"\1-ink-subtle"),
    (r"\b(bg|hover:bg)-(?:slate|gray|zinc|neutral)-(?:50|100)(?:/\d+)?\b", r"\1-counter"),
    (r"\b(border|divide|ring)-(?:slate|gray|zinc|neutral)-(?:100|200)(?:/\d+)?\b", r"\1-line"),
    (r"\b(border|divide)-(?:slate|gray|zinc|neutral)-300\b", r"\1-line-strong"),
    (r"\bbg-white\b", "bg-paper"),
    (r"\b(text|bg|border|ring|fill|stroke|from|to|via|outline|decoration|hover:bg|hover:text|hover:border|focus:ring|focus:border)-\[#16A34A\]", r"\1-accent"),
    (r"\b(text|bg|border|ring|hover:bg|hover:text|hover:border)-\[#15803D\]", r"\1-accent-strong"),
    (r"\b(bg|hover:bg)-(?:emerald|green|teal)-(?:50|100)\b", r"\1-accent-soft"),
    (r"\b(bg|hover:bg)-(?:emerald|green|teal)-(?:500|600)\b", r"\1-accent"),
    (r"\b(hover:bg)-(?:emerald|green|teal)-(?:700|800)\b", r"\1-accent-strong"),
    (r"\b(text|hover:text)-(?:emerald|green|teal)-(?:500|600|700|800)\b", r"\1-accent-strong"),
    (r"\b(border|ring|focus:ring|focus:border)-(?:emerald|green|teal)-(?:100|200|300|400|500)(?:/\d+)?\b", r"\1-accent/30"),
    (r"\b(bg|hover:bg)-(?:rose|red)-(?:50|100)\b", r"\1-danger-soft"),
    (r"\b(bg|hover:bg)-(?:rose|red)-(?:500|600|700)\b", r"\1-danger"),
    (r"\b(text|hover:text)-(?:rose|red)-(?:500|600|700|800)\b", r"\1-danger"),
    (r"\b(border|ring)-(?:rose|red)-(?:100|200|300)(?:/\d+)?\b", r"\1-danger/30"),
    (r"\b(bg|hover:bg)-(?:amber|yellow|orange)-(?:50|100)\b", r"\1-warning-soft"),
    (r"\b(text|hover:text)-(?:amber|yellow|orange)-(?:500|600|700|800|900)\b", r"\1-warning"),
    (r"\b(border|ring)-(?:amber|yellow|orange)-(?:100|200|300)(?:/\d+)?\b", r"\1-warning/30"),
]


def migrate(text: str) -> str:
    for pattern, replacement in RULES:
        text = re.sub(pattern, replacement, text)

    return text


def main(argv: list[str]) -> int:
    dry = '--dry-run' in argv
    targets = [pathlib.Path(a) for a in argv if not a.startswith('--')]
    if not targets:
        print(__doc__)
        return 2
    files = []
    for target in targets:
        files += [target] if target.is_file() else sorted(target.rglob('*.tsx'))
    changed = 0
    for path in files:
        if '__tests__' in path.parts or path.suffix != '.tsx':
            continue
        before = path.read_text(encoding='utf-8')
        after = migrate(before)
        if after != before:
            changed += 1
            print(('would change ' if dry else 'changed ') + str(path))
            if not dry:
                path.write_text(after, encoding='utf-8')
    print(f'{changed} file(s) {"would change" if dry else "changed"}')

    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
