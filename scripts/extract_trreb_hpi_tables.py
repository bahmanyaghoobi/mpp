#!/usr/bin/env python3
"""Extract MLS HPI indices, benchmark prices and annual changes."""

import argparse
import calendar
import json
import re
import sys

from extract_trreb_property_tables import extract, open_report, words_by_row


VALUE = re.compile(r"^(?:[-–—]|-?\$?[\d,]+(?:\.\d+)?%?)$")
TYPES = [
    ("hpi_composite", "Composite"),
    ("hpi_single_family_detached", "Single Family Detached"),
    ("hpi_single_family_attached", "Single Family Attached"),
    ("hpi_townhouse", "Townhouse"),
    ("hpi_apartment", "Apartment"),
]


def location_key(label):
    """Normalize documented label variants only when checking row coverage."""
    return {
        "City of Toronto Total": "City of Toronto",
        "All TRREB Area": "All TRREB Areas",
        "E. Gwillimbury": "East Gwillimbury",
        "Adjala-Tosoronti": "Adjala-Tosorontio",
    }.get(label, label)


def extract_tables(path, year, month):
    document = open_report(path, year, month)
    property_rows = extract(path, year, month)
    results = []
    for page_index in (24, 25):
        page = document[page_index]
        text = page.get_text("text")
        for pattern in (r"home price index", r"composite", r"detached", r"attached",
                        r"townhouse", r"apartment", r"benchmark",
                        rf"{calendar.month_name[month]}\s+{year}"):
            if not re.search(pattern, text, re.I):
                raise ValueError(f"Page {page_index + 1}: missing HPI heading {pattern}")
        candidate = []
        for row in words_by_row(page):
            first = next((i for i, word in enumerate(row) if VALUE.fullmatch(word[4])), len(row))
            cells = row[first:]
            if first and cells and all(VALUE.fullmatch(word[4]) for word in cells):
                location = " ".join(word[4] for word in row[:first])
                if any(word[4].startswith("$") for word in cells):
                    candidate.append((location, cells))
        complete = next((cells for _, cells in candidate if len(cells) == 15), None)
        if complete is None:
            raise ValueError(f"Page {page_index + 1}: cannot calibrate HPI columns")
        anchors = [word[2] / page.rect.width for word in complete]
        rows = []
        locations = []
        for location, cells in candidate:
            values = [None] * 15
            for word in cells:
                pos = word[2] / page.rect.width
                index = min(range(15), key=lambda i: abs(anchors[i] - pos))
                if abs(anchors[index] - pos) > 0.025 or values[index] is not None:
                    raise ValueError(f"Page {page_index + 1}, {location}: ambiguous HPI cell")
                values[index] = word[4]
            for index, value in enumerate(values):
                if value is None or value in ("-", "–", "—"):
                    continue
                if index % 3 == 1 and not value.startswith("$"):
                    raise ValueError(f"Page {page_index + 1}, {location}: invalid benchmark")
                if index % 3 == 2 and not value.endswith("%"):
                    raise ValueError(f"Page {page_index + 1}, {location}: invalid annual change")
                if index % 3 == 0 and ("$" in value or "%" in value):
                    raise ValueError(f"Page {page_index + 1}, {location}: invalid index")
            locations.append(location_key(location))
            for index, (code, label) in enumerate(TYPES):
                rows.append({
                    "location": location, "property_code": code, "property_label": label,
                    "values": values[index * 3:index * 3 + 3],
                })
        expected = {
            location_key(row["location"]) for row in property_rows
            if row["page"] == 7 + page_index % 2
        }
        actual = set(locations)
        groups = {"Toronto West", "Toronto Central", "Toronto East"}
        if len(actual) != len(locations) or actual - expected or expected - actual - groups:
            raise ValueError(f"Page {page_index + 1}: incomplete or unexpected HPI locations")
        results.append({
            "page": page_index + 1,
            "period_type": "monthly",
            "metrics": ["hpi_index", "hpi_benchmark_price", "hpi_year_over_year_change"],
            "rows": rows,
        })
    return results


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("pdf")
    parser.add_argument("year", type=int)
    parser.add_argument("month", type=int, choices=range(1, 13))
    args = parser.parse_args()
    try:
        print(json.dumps(extract_tables(args.pdf, args.year, args.month)))
    except (ValueError, RuntimeError, OSError) as exc:
        print(str(exc), file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
