#!/usr/bin/env python3
"""Extract positioned property-table cells from a TRREB Market Watch PDF."""

import argparse
import calendar
import json
import re
import sys

import fitz


PROPERTY_TITLES = [
    ("detached", r"detached"),
    ("semi_detached", r"semi-detached"),
    ("att_row_townhouse", r"att/row/(?:townhouse|twnhouse)"),
    ("condo_townhouse", r"condo townhouse"),
    ("condo_apartment", r"condo (?:apartment|apt)"),
    ("link", r"link"),
    ("co_op_apartment", r"co-op (?:apartment|apt)"),
    ("detached_condo", r"(?:detached|det) condo"),
    ("co_ownership_apartment", r"co-ownership (?:apartment|apt)"),
]

HISTORIC_PROPERTY_TITLES = [
    ("detached", r"detached houses"),
    ("semi_detached", r"semi-detached houses"),
    ("condo_townhouse", r"condominium townhouses"),
    ("condo_apartment", r"condominium apartments?"),
    ("link", r"link"),
    ("att_row_townhouse", r"attached/row/townhouse"),
    ("co_op_apartment", r"co-op apartment"),
    ("detached_condo", r"detached condominium"),
    ("co_ownership_apartment", r"co-ownership apartment"),
]

NUMBER = re.compile(r"^(?:\$?[\d,]+(?:\.\d+)?%?|[-–—])$")
HEADERS = ("Sales", "Dollar", "Average", "Median", "New", "Active", "SP/LP", "LDOM")


def words_by_row(page):
    """Group words by vertical position, ignoring decorative placeholder text."""
    words = [
        (*word[:4], "-" if word[4] == "‐" else word[4], *word[5:])
        for word in page.get_text("words") if word[4] != "Abc"
    ]
    rows = []
    for word in sorted(words, key=lambda item: (item[1], item[0])):
        if rows and abs(rows[-1][0] - word[1]) <= page.rect.height * 0.003:
            rows[-1][1].append(word)
        else:
            rows.append((word[1], [word]))
    return [sorted(row, key=lambda item: item[0]) for _, row in rows]


def candidate_rows(page, label_limit=0.16):
    """Return rows containing a location followed by positioned numeric cells."""
    rows = []
    for row in words_by_row(page):
        labels = [word for word in row if word[0] / page.rect.width < label_limit]
        cells = [word for word in row if word[0] / page.rect.width >= label_limit]
        if labels and cells and all(NUMBER.fullmatch(word[4]) for word in cells):
            rows.append((labels, cells))
    return rows


def column_anchors(page, label_limit=0.16):
    """Calibrate right-aligned cell positions from a complete detached row."""
    for _, cells in candidate_rows(page, label_limit):
        values = [word[4] for word in cells]
        if (
            len(cells) == 8
            and all(value.startswith("$") for value in values[1:4])
            and values[6].endswith("%")
        ):
            return [word[2] / page.rect.width for word in cells]
    raise ValueError("Cannot calibrate the eight property-table columns")


def validate_headers(page, anchors, first_row, historic=False):
    """Reject tables whose visible headers do not match the calibrated columns."""
    header_words = [word for word in page.get_text("words") if word[1] < first_row]
    headers = HEADERS[:-1] + (("DOM",) if historic else ("LDOM",))
    for index, label in enumerate(headers):
        matching = [
            word for word in header_words
            if re.sub(r"\d+$", "", word[4]).casefold() == label.casefold()
            or (historic and label == "SP/LP" and word[4] == "SP")
        ]
        if not any(
            min(range(8), key=lambda i: abs(anchors[i] - (word[0] + word[2]) / (2 * page.rect.width)))
            == index
            for word in matching
        ):
            raise ValueError(f"Page {page.number + 1}: unexpected {label} column")


def open_report(path, year, month):
    document = fitz.open(path)
    month_pattern = rf"{calendar.month_name[month]},?\s+{year}"
    masthead = rf"market\s+watch,?\s+{month_pattern}"
    first_page = document[0].get_text("text") if document.page_count else ""
    modern_match = re.search(masthead, first_page, re.I)
    historical_page = 24 if len(document) == 25 else 26
    historical_match = (
        year < 2020 and len(document) >= 25
        and re.search(month_pattern, first_page, re.I)
        and historical_page < len(document)
        and re.search(masthead, document[historical_page].get_text("text"), re.I)
    )
    legacy_heading = (
        rf"single[\s-]*family\s+(?:east|west|north|central)\s+"
        rf"breakdown\s*[-–—]?\s*{month_pattern}"
    )
    legacy_front_date = re.search(month_pattern, first_page, re.I) or (
        len(document) > 1 and re.search(r"market\s+watch", first_page, re.I)
        and re.search(month_pattern, document[1].get_text("text"), re.I)
    )
    legacy_match = (
        year < 2012 and 8 <= len(document) < 24
        and legacy_front_date
        and sum(bool(re.search(legacy_heading, page.get_text("text"), re.I)) for page in document[1:]) >= 2
    )
    if not (modern_match or historical_match or legacy_match):
        raise ValueError("First page does not match the requested reporting month")
    return document


def extract(path, year, month):
    document = open_report(path, year, month)
    if len(document) < 24:
        raise ValueError("Report has fewer than 24 pages")

    month_pattern = rf"{calendar.month_name[month]}\s+{year}"
    historic = year < 2020
    label_limit = 0.16
    if historic:
        sales_headers = [
            word for word in document[6].get_text("words")
            if re.fullmatch(r"Sales\d*", word[4], re.I) and word[1] < document[6].rect.height * 0.16
        ]
        if len(sales_headers) != 1:
            raise ValueError("Cannot locate the historical Sales column")
        label_limit = sales_headers[0][0] / document[6].rect.width - 0.015
    anchors = column_anchors(document[6], label_limit)
    extracted = []
    expected_locations = {}
    for page_index in range(6, 24):
        page = document[page_index]
        titles = HISTORIC_PROPERTY_TITLES if historic else PROPERTY_TITLES
        property_code, title_pattern = titles[(page_index - 6) // 2]
        text = page.get_text("text")
        title_text = re.sub(r"\s+", " ", text).replace("‐", "-")
        title = re.search(rf"(?<![\w-])({title_pattern}),?\s+{month_pattern}", title_text, re.I)
        if not title:
            raise ValueError(f"Page {page_index + 1}: unexpected property title or month")
        rows = candidate_rows(page, label_limit)
        if len(rows) < 25:
            raise ValueError(f"Page {page_index + 1}: only {len(rows)} table rows found")
        first_row = min(word[1] for word in rows[0][0])
        validate_headers(page, anchors, first_row, historic)
        sales_label = (
            "Number of Sales"
            if any(word[4] == "Number" and word[1] < first_row for word in page.get_text("words"))
            else "Sales"
        )
        locations = [" ".join(word[4] for word in labels).strip() for labels, _ in rows]
        if len(set(locations)) != len(locations):
            raise ValueError(f"Page {page_index + 1}: duplicate location rows")
        page_kind = page_index % 2
        if page_kind not in expected_locations:
            expected_locations[page_kind] = set(locations)
        elif set(locations) != expected_locations[page_kind]:
            raise ValueError(f"Page {page_index + 1}: location rows differ from the detached table")
        for labels, cells in rows:
            location = " ".join(word[4] for word in labels).strip()
            values = [None] * 8
            for word in cells:
                position = word[2] / page.rect.width
                index = min(range(8), key=lambda i: abs(anchors[i] - position))
                if abs(anchors[index] - position) > 0.035 or values[index] is not None:
                    raise ValueError(f"Page {page_index + 1}, {location}: ambiguous cell {word[4]}")
                values[index] = word[4]
            if values[0] is None or values[4] is None or values[5] is None:
                raise ValueError(f"Page {page_index + 1}, {location}: missing count cell")
            sales_text = values[0].replace(",", "")
            if sales_text.isdigit() and int(sales_text) > 0 and all(
                values[index] and values[index].startswith("$") for index in (1, 2)
            ):
                sales = int(sales_text)
                volume = int(values[1][1:].replace(",", ""))
                average = int(values[2][1:].replace(",", ""))
                if abs(volume - sales * average) > sales / 2 + 1:
                    raise ValueError(f"Page {page_index + 1}, {location}: inconsistent average price")
            extracted.append({
                "page": page_index + 1,
                "location": location,
                "property_code": property_code,
                "property_label": title.group(1),
                "sales_label": sales_label,
                "days_metric": "average_dom" if historic else "average_ldom",
                "values": values,
            })
    return extracted


def main():
    fitz.TOOLS.mupdf_display_errors(False)
    fitz.TOOLS.mupdf_display_warnings(False)
    parser = argparse.ArgumentParser()
    parser.add_argument("pdf")
    parser.add_argument("year", type=int)
    parser.add_argument("month", type=int, choices=range(1, 13))
    parser.add_argument("--validate", action="store_true")
    args = parser.parse_args()
    try:
        if args.validate:
            print(json.dumps({"pages": len(open_report(args.pdf, args.year, args.month))}))
        else:
            print(json.dumps(extract(args.pdf, args.year, args.month)))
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
