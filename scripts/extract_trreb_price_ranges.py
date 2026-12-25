#!/usr/bin/env python3
"""Extract monthly and year-to-date price-range tables from TRREB reports."""

import argparse
import calendar
import json
import re
import sys

from extract_trreb_property_tables import open_report, words_by_row


RANGE = re.compile(r"^(\$[\d,]+)\s*(?:to\s*(\$[\d,]+)|(\+))$", re.I)
NUMBER = re.compile(r"^(?:\$?[\d,]+(?:\.\d+)?%?|[-–—])$")
PROPERTY_CODES = [
    "detached", "semi_detached", "att_row_townhouse", "condo_townhouse",
    "condo_apartment", "link", "co_op_apartment", "detached_condo",
    "co_ownership_apartment", "total",
]
HEADER = re.compile(
    r"(Detached)\s+(Semi-Detached)\s+(Att/Row/(?:Twnhouse|Townhouse))\s+"
    r"(Condo\s+Townhouse)\s+(Condo\s+(?:Apt|Apartment))\s+(Link)\s+"
    r"(Co-Op\s+(?:Apt|Apartment))\s+((?:Det|Detached)\s+Condo)\s+"
    r"(Co-Ownership\s+(?:Apt|Apartment))\s+(Total)", re.I
)


def range_row(row):
    """Identify a price-range label and its remaining positioned cells."""
    for length in (3, 2, 1):
        if len(row) <= length:
            continue
        label = " ".join(word[4] for word in row[:length])
        match = RANGE.fullmatch(label)
        if match:
            return label, match, row[length:]
    return None


def map_cells(cells, anchors, width, context):
    """Map centered values to columns without inferring missing cells."""
    values = [None] * 10
    for word in cells:
        if not NUMBER.fullmatch(word[4]):
            raise ValueError(f"{context}: unrecognized cell {word[4]}")
        center = (word[0] + word[2]) / (2 * width)
        index = min(range(10), key=lambda i: abs(anchors[i] - center))
        if abs(anchors[index] - center) > 0.025 or values[index] is not None:
            raise ValueError(f"{context}: ambiguous cell {word[4]}")
        values[index] = word[4]
    return values


def integer(value, context):
    """Convert a reported sales count for arithmetic validation."""
    if value is None or value in ("-", "–", "—"):
        return None
    if not re.fullmatch(r"[\d,]+", value):
        raise ValueError(f"{context}: invalid sales count {value}")
    return int(value.replace(",", ""))


def extract_tables(path, year, month):
    document = open_report(path, year, month)
    if len(document) < 2:
        raise ValueError("Report has fewer than two pages")
    page = document[1]
    text = page.get_text("text")
    if not re.search(r"sales\s+by\s+price\s+range\s+and\s+house\s+type", text, re.I):
        raise ValueError("Page 2: missing price-range heading")
    if not re.search(rf"{calendar.month_name[month]}\s+{year}", text, re.I):
        raise ValueError("Page 2: missing reporting month")
    if not re.search(rf"year-to-date,?\s+{year}", text, re.I):
        raise ValueError("Page 2: missing year-to-date heading")

    raw_rows = words_by_row(page)
    ranges = [(row, parsed) for row in raw_rows if (parsed := range_row(row))]
    starts = [i for i, (_, (_, match, _)) in enumerate(ranges)
              if int(match.group(1)[1:].replace(",", "")) == 0]
    if len(starts) != 2 or starts[0] != 0:
        raise ValueError("Page 2: expected two price-range tables")
    groups = [ranges[:starts[1]], ranges[starts[1]:]]
    dated_rows = [" ".join(word[4] for word in row) for row in raw_rows
                  if row[0][1] < groups[0][0][0][0][1]]
    if not any(re.search(rf"{calendar.month_name[month]}\s+{year}", row, re.I) for row in dated_rows):
        raise ValueError("Page 2: the first price table is not labelled with the reporting month")
    between = [" ".join(word[4] for word in row) for row in raw_rows
               if groups[0][-1][0][0][1] < row[0][1] < groups[1][0][0][0][1]]
    if not any(re.search(rf"year-to-date,?\s+{year}", row, re.I) for row in between):
        raise ValueError("Page 2: the second price table is not labelled year-to-date")
    results = []
    split = (groups[0][-1][0][0][1] + groups[1][0][0][0][1]) / 2
    for group_index, group in enumerate(groups):
        period = ("monthly", "year_to_date")[group_index]
        context = f"Page 2 {period}"
        section_rows = [row for row in raw_rows if (row[0][1] < split) == (group_index == 0)]
        headers = [" ".join(word[4] for word in row) for row in section_rows]
        labels = [match.groups() for header in headers if (match := HEADER.search(header))]
        if not labels or any(label != labels[0] for label in labels):
            raise ValueError(f"{context}: unexpected property columns")
        complete = next((cells for _, (_, _, cells) in group
                         if len(cells) == 10 and all(re.fullmatch(r"[\d,]+", w[4]) for w in cells)), None)
        if complete is None:
            complete = next((cells for _, (_, _, cells) in ranges
                             if len(cells) == 10 and all(re.fullmatch(r"[\d,]+", w[4]) for w in cells)), None)
        if complete is None:
            raise ValueError(f"{context}: cannot calibrate price-range columns")
        anchors = [(word[0] + word[2]) / (2 * page.rect.width) for word in complete]
        rows = []
        expected_lower = 0
        for _, (label, match, cells) in group:
            lower = int(match.group(1)[1:].replace(",", ""))
            upper = int(match.group(2)[1:].replace(",", "")) if match.group(2) else None
            if lower != expected_lower or (upper is not None and upper < lower):
                raise ValueError(f"{context}: non-contiguous price range {label}")
            expected_lower = None if upper is None else upper + 1
            values = map_cells(cells, anchors, page.rect.width, f"{context}, {label}")
            numbers = [integer(value, context) for value in values]
            if all(value is not None for value in numbers) and sum(numbers[:9]) != numbers[9]:
                raise ValueError(f"{context}, {label}: sales do not add up")
            rows.append({"label": label, "lower": lower, "upper": upper, "values": values})
        if not rows or rows[-1]["upper"] is not None:
            raise ValueError(f"{context}: missing open-ended price range")

        summaries = {}
        for row in section_rows:
            tokens = [word[4] for word in row]
            text = " ".join(tokens)
            if re.match(r"^sales\s+by\s+price", text, re.I):
                continue
            for key, pattern in (
                ("sales", r"^(?:Total )?Sales(?:\s|$)"),
                ("share_of_sales", r"^Share of Total Sales(?:\s|$)"),
                ("average_price", r"^Average Price(?:\s|$)"),
            ):
                if not re.match(pattern, text, re.I):
                    continue
                first = next((i for i, word in enumerate(row)
                              if (word[0] + word[2]) / (2 * page.rect.width) > anchors[0] - 0.025), len(row))
                if key in summaries:
                    raise ValueError(f"{context}: duplicate {key} summary")
                summaries[key] = map_cells(row[first:], anchors, page.rect.width, f"{context}, {key}")
        if set(summaries) != {"sales", "share_of_sales", "average_price"}:
            raise ValueError(f"{context}: missing summary rows")
        sales = [integer(value, context) for value in summaries["sales"]]
        if any(value is None for value in sales):
            raise ValueError(f"{context}: missing summary sales value")
        for value in summaries["share_of_sales"]:
            if value is not None and value not in ("-", "–", "—") and not value.endswith("%"):
                raise ValueError(f"{context}: invalid share of sales")
        for value in summaries["average_price"]:
            if value is not None and value not in ("-", "–", "—") and not value.startswith("$"):
                raise ValueError(f"{context}: invalid average price")
        warnings = []
        for index in range(10):
            values = [integer(row["values"][index], context) for row in rows]
            if sales[index] is not None and all(value is not None for value in values):
                if sum(values) != sales[index]:
                    warnings.append(
                        f"{PROPERTY_CODES[index]}: price ranges sum to {sum(values)} "
                        f"but summary reports {sales[index]}"
                    )
        results.append({
            "page": 2, "period_type": period, "property_codes": PROPERTY_CODES,
            "property_labels": list(labels[0]), "rows": rows, "summaries": summaries,
            "warnings": warnings,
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
