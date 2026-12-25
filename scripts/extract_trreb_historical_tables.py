#!/usr/bin/env python3
"""Extract reported historical sales and average-price tables."""

import argparse
import calendar
import json
import re
import sys

from extract_trreb_property_tables import open_report, words_by_row


VALUE = re.compile(r"^(?:[\d,]+|\$[\d,]+|[-‐–—])$")
MONTHS = {name.casefold(): index for index, name in enumerate(calendar.month_name) if name}


def table_rows(page, right_limit):
    """Group only the table's words so neighboring notes cannot split a row."""
    words = [word for word in page.get_text("words") if word[0] / page.rect.width < right_limit]
    grouped = []
    for word in sorted(words, key=lambda item: (item[1], item[0])):
        if grouped and abs(grouped[-1][0] - word[1]) <= page.rect.height * 0.003:
            grouped[-1][1].append(word)
        else:
            grouped.append((word[1], [word]))
    return [sorted(row, key=lambda word: word[0]) for _, row in grouped]


def extract_tables(path, year, month):
    document = open_report(path, year, month)
    short_report = (2011, 7) <= (year, month) <= (2012, 1)
    page_number = 25 if short_report else 27
    if len(document) < page_number or (short_report and len(document) != 25):
        raise ValueError(f"Report has an unexpected number of pages for page {page_number} tables")
    page = document[page_number - 1]
    rows = words_by_row(page)
    headings = []
    for row in rows:
        text = " ".join(word[4] for word in row if word[0] < page.rect.width * 0.3)
        match = re.search(r"\b(?:(\d{4})\s+monthly\b|monthly\s+statistics\s+(\d{4})\b)", text, re.I)
        if match:
            headings.append((row[0][1], int(next(group for group in match.groups() if group))))
    if not headings and short_report and (year, month) <= (2011, 9):
        words = page.get_text("words")
        for word in words:
            if word[4] != str(year) or word[0] >= page.rect.width * 0.14:
                continue
            if any(other[4].casefold().startswith("statistics") and other[0] >= word[2]
                   and abs(other[1] - word[1]) <= 5 for other in words):
                headings.append((word[1] - 5, year))
    expected_years = [year] if short_report and (year, month) <= (2011, 9) else [year - 1, year]
    if [heading[1] for heading in headings] != expected_years:
        raise ValueError(f"Page {page_number}: missing or unexpected monthly table headings")
    if not re.search(r"historic\s+annual", page.get_text("text"), re.I):
        raise ValueError(f"Page {page_number}: missing historical annual heading")

    complete = next((row for row in rows
                     if row[0][0] < page.rect.width * 0.14
                     and (re.fullmatch(r"\d{4}", row[0][4]) or row[0][4].casefold() in MONTHS)
                     if len(row) >= 3 and re.fullmatch(r"[\d,]+", row[1][4])
                     and re.fullmatch(r"\$?[\d,]+", row[2][4])), None)
    if complete is None:
        raise ValueError(f"Page {page_number}: cannot calibrate historical table")
    anchors = [(word[0] + word[2]) / (2 * page.rect.width) for word in complete[1:3]]
    candidates = []
    for row in table_rows(page, anchors[1] + 0.02):
        first = row[0][4].replace("‐", "-")
        if not (re.fullmatch(r"\d{4}", first) or first.casefold() in MONTHS
                or first.casefold() in ("annual", "year-to-date")
                or [word[4].casefold() for word in row[:3]] == ["year", "to", "date"]):
            continue
        if row[0][0] < page.rect.width * 0.14:
            candidates.append(row)
    annual = []
    monthly = {table_year: [] for table_year in expected_years}
    for row in candidates:
        split_label = [word[4].casefold() for word in row[:3]] == ["year", "to", "date"]
        label = " ".join(word[4] for word in row[:3]) if split_label else row[0][4]
        normalized_label = label.replace("‐", "-")
        y = row[0][1]
        if y < headings[0][0]:
            if not re.fullmatch(r"\d{4}", label):
                continue
            row_year = int(label)
            if not 1900 <= row_year < year:
                raise ValueError(f"Page {page_number}: unexpected historical year")
            target = annual
            period = "annual"
            row_month = None
        else:
            row_year = next(heading_year for heading_y, heading_year in reversed(headings) if y >= heading_y)
            target = monthly[row_year]
            row_month = MONTHS.get(normalized_label.casefold())
            if row_month:
                period = "monthly"
            elif normalized_label.casefold() in ("annual", "year-to-date", "year to date"):
                period = ("year_to_date" if normalized_label.casefold() != "annual"
                          or (row_year == year and month < 12) else "annual")
            else:
                continue
        values = [None, None]
        for word in row[3 if split_label else 1:]:
            position = (word[0] + word[2]) / (2 * page.rect.width)
            index = min(range(2), key=lambda i: abs(anchors[i] - position))
            if abs(anchors[index] - position) > 0.035:
                continue
            if not VALUE.fullmatch(word[4]) or values[index] is not None:
                raise ValueError(f"Page {page_number} {row_year} {label}: ambiguous value")
            values[index] = "-" if word[4] == "‐" else word[4]
        if values[0] not in (None, "-", "–", "—") and not re.fullmatch(r"[\d,]+", values[0]):
            raise ValueError(f"Page {page_number} {row_year} {label}: invalid sales")
        if values[1] not in (None, "-", "–", "—") and not re.fullmatch(r"\$?[\d,]+", values[1]):
            raise ValueError(f"Page {page_number} {row_year} {label}: invalid average price")
        if (values[0] in (None, "-", "–", "—")) != (values[1] in (None, "-", "–", "—")):
            raise ValueError(f"Page {page_number} {row_year} {label}: incomplete values")
        if values[0] in (None, "-", "–", "—") and (
            period != "monthly" or row_year < year or row_month <= month
        ):
            raise ValueError(f"Page {page_number} {row_year} {label}: missing historical values")
        target.append({"label": label, "year": row_year, "month": row_month,
                       "period_type": period, "values": values})

    years = [row["year"] for row in annual]
    if len(years) < 5 or years != sorted(set(years)):
        raise ValueError(f"Page {page_number}: incomplete or duplicate historical annual rows")
    for row_year, table in monthly.items():
        months = [row["month"] for row in table if row["month"] is not None]
        if months != list(range(1, 13)):
            raise ValueError(f"Page {page_number}: incomplete or duplicate {row_year} monthly rows")
        summaries = [row for row in table if row["month"] is None]
        if len(summaries) != 1:
            raise ValueError(f"Page {page_number}: missing {row_year} annual or year-to-date summary")
    return {
        "page": page_number, "annual": annual,
        "monthly": [row for table_year in expected_years for row in monthly[table_year]],
    }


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
