#!/usr/bin/env python3
"""Extract validated monthly single-family district tables from older reports."""

import argparse
import json
import re
import sys

import fitz

from extract_trreb_property_tables import open_report, words_by_row


DISTRICT = re.compile(r"^[ECNW]-?\d{1,2}$", re.I)
VALUE = re.compile(r"^(?:\$?[\d,]+(?:\.\d+)?%?|[-–—]|N/A)$", re.I)
REGIONS = {"E", "C", "N", "W"}


def header_metrics(row):
    """Identify a monthly table from its published column headings."""
    words = [word[4].casefold().replace("‐", "-") for word in row]
    if "area" not in words or "sales" not in words or "volume" not in words:
        return None
    if "listed" in words and any(word.replace("-", "") == "reruns" for word in words):
        return ["listed", "reruns", "sales", "dollar_volume", "average_price", "median_price"]
    if "active" in words and "new" in words and any("dom" in word for word in words):
        first = ["active_listings", "new_listings"] if words.index("active") < words.index("new") else [
            "new_listings", "active_listings"
        ]
        return first + ["sales", "dollar_volume", "average_price", "median_price", "average_dom", "average_sale_to_list_ratio"]
    return None


def parse_value(raw):
    """Parse a published number without interpreting a dash as zero."""
    if raw is None or raw.upper() in ("-", "–", "—", "N/A"):
        return None
    if not VALUE.fullmatch(raw):
        raise ValueError(f"Invalid table value: {raw}")
    return float(raw.replace("$", "").replace(",", "").replace("%", ""))


def extract_tables(path, year, month):
    """Return district observations with their source pages and exact labels."""
    document = open_report(path, year, month)
    if len(document) >= 24:
        raise ValueError("This extractor supports only the older district layout")
    tables = []
    seen = set()
    regions = set()
    for page_index, page in enumerate(document):
        rows = words_by_row(page)
        headers = [(index, header_metrics(row)) for index, row in enumerate(rows)]
        for header_index, metrics in headers:
            if not metrics:
                continue
            end = next((index for index in range(header_index + 1, len(rows))
                        if any(word[4].casefold() == "area" for word in rows[index])
                        and any(word[4].casefold() == "sales" for word in rows[index])), len(rows))
            expected_count = len(metrics)
            candidates = []
            for row in rows[header_index + 1:end]:
                if not DISTRICT.fullmatch(row[0][4]):
                    continue
                if len(row) > expected_count + 1 or not all(VALUE.fullmatch(word[4]) for word in row[1:]):
                    raise ValueError(f"Page {page_index + 1}: incomplete or ambiguous district row {row[0][4]}")
                candidates.append(row)
            if not candidates:
                raise ValueError(f"Page {page_index + 1}: monthly table has no district rows")
            complete = next((row for row in candidates if len(row) == expected_count + 1), None)
            if complete is None:
                raise ValueError(f"Page {page_index + 1}: cannot calibrate monthly table")
            anchors = [word[2] / page.rect.width for word in complete[1:]]
            page_rows = []
            for row in candidates:
                label = row[0][4]
                if label in seen:
                    raise ValueError(f"Duplicate district row: {label}")
                seen.add(label)
                regions.add(label[0].upper())
                values = [None] * expected_count
                for word in row[1:]:
                    position = word[2] / page.rect.width
                    index = min(range(expected_count), key=lambda item: abs(position - anchors[item]))
                    if abs(position - anchors[index]) > 0.035 or values[index] is not None:
                        raise ValueError(f"Page {page_index + 1}: misplaced cell for {label}")
                    values[index] = word[4]
                parsed = [parse_value(value) for value in values]
                sales = parsed[metrics.index("sales")]
                volume = parsed[metrics.index("dollar_volume")]
                average = parsed[metrics.index("average_price")]
                if sales is not None and sales > 0 and volume is not None and average is not None:
                    if abs(volume - sales * average) > sales / 2 + 1:
                        raise ValueError(f"Page {page_index + 1}: inconsistent average price for {label}")
                page_rows.append({"location": label, "values": values})
            tables.append({"page": page_index + 1, "metrics": metrics, "rows": page_rows})
    if regions != REGIONS or any(sum(label.upper().startswith(region) for label in seen) < 10 for region in REGIONS):
        raise ValueError("Incomplete district coverage")
    breakdown_locations = set()
    for page in document:
        if not re.search(r"single[\s-]*family\s+(?:east|west|north|central)\s+breakdown",
                         page.get_text("text"), re.I):
            continue
        for row in words_by_row(page):
            if DISTRICT.fullmatch(row[0][4]) and any(
                re.fullmatch(r"\$?[1-9][\d,]*(?:\.\d+)?%?", word[4]) for word in row[1:]
            ):
                breakdown_locations.add(row[0][4])
    missing = breakdown_locations - seen
    if missing:
        raise ValueError(f"Districts with published property data are missing: {', '.join(sorted(missing))}")
    return {"tables": tables}


def main():
    fitz.TOOLS.mupdf_display_errors(False)
    fitz.TOOLS.mupdf_display_warnings(False)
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
    finally:
        warnings = fitz.TOOLS.mupdf_warnings()
        if warnings:
            print(f"PDF library warnings:\n{warnings}", file=sys.stderr)
    return 0


if __name__ == "__main__":
    sys.exit(main())
