#!/usr/bin/env python3
"""Compare readme.txt with the translation (PO) of its WordPress.org Stable Readme.

WordPress.org turns readme.txt into translatable strings (headings, list items,
paragraphs, the plugin name, the short description and the screenshot captions)
and writes them as HTML: **bold** -> <strong>, `code` -> <code>, [text](url) ->
<a href="url">, and & < > escaped. This script makes the same strings from the
readme and compares them with the msgids of the PO, both ways:

  * a msgid that is not in the readme: the readme changed and the PO still has
    the old text (or the msgid was mistyped);
  * a readme string that has no msgid: new text that the PO does not translate yet.

It also lists entries with an empty msgstr.

Usage:
  check-readme-po.py [readme.txt] [docs/wporg/<slug>-stable-readme-ja.po]

Exit status: 0 when both sides match and every entry is translated, 1 otherwise,
2 on a usage or file error.
"""

import glob
import re
import sys

# Sections whose own heading is not translated (WordPress.org shows them as tabs).
STANDARD_SECTIONS = {
    'description',
    'installation',
    'frequently asked questions',
    'faq',
    'screenshots',
    'changelog',
    'upgrade notice',
}
# Upgrade Notice is not sent to translate.wordpress.org.
SKIPPED_SECTIONS = {'upgrade notice'}
VERSION_HEADING = re.compile(r'^v?\d+(\.\d+)*([-.\w]*)$')


def to_html(text):
    """Write a readme fragment the way the WordPress.org parser does."""
    text = text.replace('&', '&amp;').replace('<', '&lt;').replace('>', '&gt;')
    text = re.sub(r'\*\*(.+?)\*\*', r'<strong>\1</strong>', text)
    text = re.sub(r'`(.+?)`', r'<code>\1</code>', text)
    text = re.sub(r'\[(.+?)\]\((.+?)\)', r'<a href="\2">\1</a>', text)
    return text


def readme_strings(path):
    """Return the translatable strings of a readme, in order, without duplicates."""
    with open(path, encoding='utf-8') as handle:
        lines = handle.read().splitlines()

    found = []

    def add(text):
        text = to_html(text.strip())
        if text and text not in found:
            found.append(text)

    # Plugin name, header fields, short description.
    index = 0
    while index < len(lines) and not lines[index].strip():
        index += 1
    name = re.match(r'^===\s*(.+?)\s*===$', lines[index].strip()) if index < len(lines) else None
    if not name:
        raise ValueError(f'{path}: the first line is not "=== Plugin Name ==="')
    add(name.group(1))
    index += 1
    while index < len(lines) and re.match(r'^[A-Za-z][\w ]*:\s', lines[index]):
        index += 1
    while index < len(lines) and not lines[index].strip():
        index += 1
    if index < len(lines) and not lines[index].startswith('=='):
        add(lines[index])
        index += 1

    section = ''
    paragraph = []

    def flush():
        if paragraph:
            add(' '.join(part.strip() for part in paragraph))
            paragraph.clear()

    for line in lines[index:]:
        stripped = line.strip()
        section_heading = re.match(r'^==\s*([^=].*?)\s*==$', stripped)
        if section_heading:
            flush()
            section = section_heading.group(1).lower()
            if section not in STANDARD_SECTIONS:
                add(section_heading.group(1))
            continue
        if section in SKIPPED_SECTIONS:
            continue
        if not stripped:
            flush()
            continue
        heading = (
            re.match(r'^===\s*(.+?)\s*===$', stripped)
            or re.match(r'^=\s*(.+?)\s*=$', stripped)
            or re.match(r'^#{1,6}\s+(.+?)\s*#*$', stripped)
        )
        if heading:
            flush()
            if not ('changelog' == section and VERSION_HEADING.match(heading.group(1))):
                add(heading.group(1))
            continue
        item = re.match(r'^(?:[*+-]|\d+\.)\s+(.*)$', stripped)
        if item:
            flush()
            add(item.group(1))
            continue
        paragraph.append(stripped)
    flush()
    return found


def po_entries(path):
    """Return (msgid, msgstr) pairs of a PO file, skipping the header."""
    with open(path, encoding='utf-8') as handle:
        lines = handle.read().splitlines()

    def unquote(value):
        value = value.strip()
        if not (value.startswith('"') and value.endswith('"')):
            raise ValueError(f'{path}: not a quoted PO string: {value[:60]}')
        value = value[1:-1]
        return re.sub(
            r'\\(.)',
            lambda m: {'n': '\n', 't': '\t'}.get(m.group(1), m.group(1)),
            value,
        )

    entries = []
    current = None
    field = None
    for line in lines:
        if line.startswith('msgid '):
            if current is not None:
                entries.append(current)
            current = {'msgid': unquote(line[6:]), 'msgstr': ''}
            field = 'msgid'
        elif line.startswith('msgstr ') and current is not None:
            current['msgstr'] = unquote(line[7:])
            field = 'msgstr'
        elif line.startswith('"') and current is not None and field:
            current[field] += unquote(line)
        else:
            field = None if not line.strip() or line.startswith('#') else field
    if current is not None:
        entries.append(current)
    return [(e['msgid'], e['msgstr']) for e in entries if e['msgid']]


def main(argv):
    if len(argv) > 3 or (len(argv) > 1 and argv[1] in ('-h', '--help')):
        print(__doc__.strip())
        return 2 if len(argv) > 3 else 0
    readme = argv[1] if len(argv) > 1 else 'readme.txt'
    po = argv[2] if len(argv) > 2 else None
    if po is None:
        candidates = sorted(glob.glob('docs/wporg/*-stable-readme-ja.po'))
        if len(candidates) != 1:
            print('Give the PO path: found ' + str(len(candidates)) + ' docs/wporg/*-stable-readme-ja.po files.', file=sys.stderr)
            return 2
        po = candidates[0]

    try:
        strings = readme_strings(readme)
        entries = po_entries(po)
    except (OSError, ValueError) as error:
        print(f'error: {error}', file=sys.stderr)
        return 2

    msgids = [msgid for msgid, _ in entries]
    stale = [msgid for msgid in msgids if msgid not in strings]
    new = [text for text in strings if text not in msgids]
    untranslated = [msgid for msgid, msgstr in entries if not msgstr.strip()]

    print(f'readme strings: {len(strings)}, PO msgids: {len(msgids)}')
    for title, items in (
        ('msgids not in the readme (old or mistyped text)', stale),
        ('readme strings with no msgid (not translated yet)', new),
        ('msgids with an empty msgstr', untranslated),
    ):
        print(f'{title}: {len(items)}')
        for text in items:
            print('  - ' + (text if len(text) <= 160 else text[:157] + '...'))

    return 1 if stale or new or untranslated else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
