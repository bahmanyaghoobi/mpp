#!/usr/bin/env python3
"""Extract numbered report notes from the final TRREB Market Watch page."""

import argparse
import json
import re
import sys

import fitz

from extract_trreb_property_tables import open_report


NOTE_START = re.compile(r'^(\d{1,2})(?:\s*[-.]\s*|\s*)(?=[A-Za-z"“])')


def extract_notes(path, year, month):
    document = open_report(path, year, month)
    short_report = (2011, 7) <= (year, month) <= (2012, 1)
    page_number = 25 if short_report else 27
    if len(document) < page_number or (short_report and len(document) != 25):
        raise ValueError(f"Report has an unexpected number of pages for page {page_number} notes")
    page = document[page_number - 1]
    matches = [word for word in page.get_text("words") if word[4].casefold() == "notes"]
    if len(matches) != 1:
        raise ValueError(f"Page {page_number}: missing or duplicate notes heading")
    heading = matches[0]
    clip = fitz.Rect(heading[0] - 2, heading[3], page.rect.width, page.rect.height)
    notes = []
    for source_line in page.get_text("text", clip=clip).splitlines():
        line = source_line.strip()
        if not line or re.match(r"^(?:market\s+watch|copyright|toronto\s+(?:regional\s+)?real\s+estate\s+board)\b", line, re.I):
            continue
        if re.fullmatch(r"\d+", line):
            continue
        match = NOTE_START.match(line)
        if match and 1 <= int(match.group(1)) <= 10:
            notes.append({"number": int(match.group(1)), "text": line})
        elif notes:
            notes[-1]["text"] += "\n" + line
    numbers = [note["number"] for note in notes]
    required = range(1, 8) if (2011, 7) <= (year, month) <= (2011, 10) else range(1, 10)
    if len(set(numbers)) != len(numbers) or not set(required).issubset(numbers):
        raise ValueError(f"Page {page_number}: incomplete or duplicate report notes")
    return {"page": page_number, "heading": "Notes", "notes": notes}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("pdf")
    parser.add_argument("year", type=int)
    parser.add_argument("month", type=int, choices=range(1, 13))
    args = parser.parse_args()
    try:
        print(json.dumps(extract_notes(args.pdf, args.year, args.month)))
    except (ValueError, RuntimeError, OSError) as exc:
        print(str(exc), file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
