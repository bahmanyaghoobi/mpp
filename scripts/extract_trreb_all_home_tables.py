#!/usr/bin/env python3
"""Extract monthly and year-to-date all-home tables from Market Watch."""

import argparse
import calendar
import json
import re
import sys

from extract_trreb_property_tables import NUMBER, extract, open_report, words_by_row


MONTHLY = [
    "sales", "dollar_volume", "average_price", "median_price", "new_listings",
    "sales_to_new_listings_trend", "active_listings", "months_of_inventory_trend",
    "average_sale_to_list_ratio",
]
YEAR_TO_DATE = ["sales", "dollar_volume", "average_price", "median_price", "new_listings",
                "average_sale_to_list_ratio"]
EARLY_MONTHLY = ["sales", "dollar_volume", "average_price", "median_price", "new_listings",
                 "active_listings", "average_sale_to_list_ratio"]
HISTORIC_LABELS = {
    "sales": r"Number of Sales",
    "dollar_volume": r"Dollar Volume\d*",
    "average_price": r"(?:Avg\. Price Level|Average Price\d*)",
    "median_price": r"Median Price\d*",
    "new_listings": r"New Listings\d*",
    "sales_to_new_listings_trend": r"SNLR \(Trend\)\d*",
    "active_listings": r"Active Listings\d*",
    "months_of_inventory_trend": r"Mos\. Inv\. \(Trend\)\d*",
    "average_sale_to_list_ratio": r"Avg\. SP/LP\d*",
    "average_dom": r"Avg\. DOM\d*",
}


def location_key(label):
    """Normalize a known heading difference solely for completeness checks."""
    return "City of Toronto" if label == "City of Toronto Total" else label


def extract_tables(path, year, month):
    document = open_report(path, year, month)
    property_rows = extract(path, year, month)
    expected = {
        page: {location_key(row["location"]) for row in property_rows if row["page"] == page}
        for page in (7, 8)
    }
    results = []
    for page_index in range(2, 6):
        page = document[page_index]
        text = page.get_text("text").replace("‐", "-")
        is_monthly = page_index < 4
        period = rf"{calendar.month_name[month]}\s+{year}" if is_monthly else rf"year-to-date\s+{year}"
        title = re.search(rf"all\s+home\s+types,\s*{period}", text, re.I)
        if not title:
            raise ValueError(f"Page {page_index + 1}: unexpected table title")
        has_snlr = bool(re.search(r"\bSNLR\b", text, re.I))
        has_inventory = bool(re.search(r"\bInv", text, re.I))
        if is_monthly and has_snlr != has_inventory:
            raise ValueError(f"Page {page_index + 1}: incomplete trend or inventory headers")
        if is_monthly and not re.search(r"\bActive\b", text, re.I):
            raise ValueError(f"Page {page_index + 1}: missing active listings header")
        if is_monthly and not has_snlr and (year, month) > (2011, 10):
            raise ValueError(f"Page {page_index + 1}: missing trend or inventory header")
        metrics = (MONTHLY if has_snlr else EARLY_MONTHLY) if is_monthly else YEAR_TO_DATE
        metrics = metrics + (["average_dom"] if year < 2020 else ["average_ldom", "average_pdom"])
        labels = None
        if year == 2011 and 7 <= month <= 11:
            lines = [re.sub(r"\s+", " ", line).strip() for line in text[title.end():].splitlines() if line.strip()]
            labels = lines[1:1 + len(metrics)]
            if len(labels) != len(metrics) or any(
                not re.fullmatch(HISTORIC_LABELS[metric], label, re.I)
                for metric, label in zip(metrics, labels)
            ):
                raise ValueError(f"Page {page_index + 1}: unexpected historical metric labels")
        for required in ("Sales", "Dollar", "Median", "New"):
            if not re.search(rf"\b{required}\b", text, re.I):
                raise ValueError(f"Page {page_index + 1}: missing {required} header")
        if not re.search(r"\b(?:Average|Avg\.)\s+Price", text, re.I):
            raise ValueError(f"Page {page_index + 1}: missing Average Price header")
        if not re.search(r"\b(?:LDOM|DOM)", text, re.I):
            raise ValueError(f"Page {page_index + 1}: missing days-on-market header")
        rows = []
        anchors = None
        for words in words_by_row(page):
            first = next((i for i, word in enumerate(words) if NUMBER.fullmatch(word[4])), len(words))
            cells = words[first:]
            if not first or len(cells) != len(metrics) or not all(NUMBER.fullmatch(word[4]) for word in cells):
                continue
            location = " ".join(word[4] for word in words[:first])
            values = [word[4] for word in cells]
            percentages = [metrics.index("average_sale_to_list_ratio")]
            if "sales_to_new_listings_trend" in metrics:
                percentages.append(metrics.index("sales_to_new_listings_trend"))
            if any(values[i] not in ("-", "–", "—") and not values[i].endswith("%")
                   for i in percentages):
                raise ValueError(f"Page {page_index + 1}, {location}: invalid percentage cell")
            positions = [word[2] / page.rect.width for word in cells]
            if anchors is None:
                anchors = positions
            elif any(abs(position - anchor) > 0.025 for position, anchor in zip(positions, anchors)):
                raise ValueError(f"Page {page_index + 1}, {location}: ambiguous column positions")
            sales = values[0].replace(",", "")
            if sales.isdigit() and int(sales) > 0:
                try:
                    volume = int(values[1].lstrip("$").replace(",", ""))
                    average = int(values[2].lstrip("$").replace(",", ""))
                except ValueError as exc:
                    raise ValueError(f"Page {page_index + 1}, {location}: invalid monetary value") from exc
                if abs(volume - int(sales) * average) > int(sales) / 2 + 1:
                    raise ValueError(f"Page {page_index + 1}, {location}: inconsistent average price")
            rows.append({"location": location, "values": values})
        actual = [location_key(row["location"]) for row in rows]
        if len(actual) != len(set(actual)) or set(actual) != expected[7 + page_index % 2]:
            raise ValueError(f"Page {page_index + 1}: incomplete or duplicate location rows")
        result = {
            "page": page_index + 1,
            "period_type": "monthly" if is_monthly else "year_to_date",
            "metrics": metrics,
            "rows": rows,
        }
        if labels is not None:
            result["metric_labels"] = labels
        results.append(result)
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
