#!/usr/bin/env python3
"""Extract older district property-type breakdowns without inventing fields."""

import argparse
import json
import re
import statistics
import sys
from decimal import Decimal, ROUND_HALF_UP

import fitz

from extract_trreb_legacy_tables import DISTRICT, REGIONS, VALUE, extract_tables as extract_district_tables, parse_value
from extract_trreb_property_tables import open_report, words_by_row


PROPERTY_NAMES = [
    ("semi_detached", r"semi[-‐]detached\s+houses"),
    ("detached", r"detached\s+houses"),
    ("condo_townhouse", r"(?:townhouse\s+condominiums?|condo\s+townhouse)"),
    ("condo_apartment", r"(?:condominium\s+apartments?|condo\s+(?:apartments?|apt\.?))"),
    ("link", r"link(?:\s+houses)?"),
    ("att_row_townhouse", r"(?:attached/row(?:/townhouse)?|att/row/twnhouse)"),
    ("co_op_apartment", r"co[-‐]op\s+(?:apartments?|apt\.?)"),
    ("detached_condo", r"(?:detached\s+condominiums?|detached\s+condo|det\s+condo)"),
]
PROPERTY_PATTERN = re.compile(
    "|".join(f"(?P<{code}>{pattern})" for code, pattern in PROPERTY_NAMES), re.I
)
MERGED_PRICE_RATIO = re.compile(r"^(\$\d{1,3}(?:,\d{3})+)(\d+(?:,\d{3})*\.\d+)$")
MERGED_SALES_PRICE = re.compile(r"^(\d+)(\$\d{1,3}(?:,\d{3})+)$")


def headings(row):
    """Identify published property-type headings in visual order."""
    text = " ".join(word[4] for word in row)
    return [(match.lastgroup, match.group()) for match in PROPERTY_PATTERN.finditer(text)]


def column_groups(row, number_of_types):
    """Identify each table's numeric columns from its visible header."""
    sales_indexes = [
        index for index, word in enumerate(row)
        if word[4].casefold() == "sales"
        or (word[4].casefold() == "sale" and index + 1 < len(row)
            and row[index + 1][4].casefold().rstrip(".") in ("av", "avg", "average"))
    ]
    if len(sales_indexes) != number_of_types:
        return None
    area_indexes = [index for index, word in enumerate(row) if word[4].casefold() == "area"]
    modern = len(area_indexes) == number_of_types
    groups = []
    for index, sales_index in enumerate(sales_indexes):
        start = area_indexes[index] if modern else sales_index
        end = (area_indexes[index + 1] if modern else sales_indexes[index + 1]) if index + 1 < number_of_types else len(row)
        words = row[start:end]
        prices = [word for word in words if word[4].casefold() == "price"]
        sales = row[sales_index]
        if len(prices) != 2 or sales is None:
            return None
        if modern:
            active = next((word for word in words if word[4].casefold() == "act"), None)
            ratio = next((word for word in words if word[4].casefold() == "s-a"), None)
            list_label = next((word for word in words if word[4].casefold() == "list"), None)
            if not all((active, ratio, list_label)):
                return None
            metrics = ["active_listings", "sales", "average_price", "median_price",
                       "legacy_sales_to_active_ratio", "average_sale_to_list_ratio"]
            anchors = [word[2] for word in (active, sales, prices[0], prices[1], ratio, list_label)]
            label_anchor = row[area_indexes[index]][0]
        else:
            metrics = ["sales", "average_price", "median_price"]
            anchors = [word[2] for word in (sales, prices[0], prices[1])]
            label_anchor = None
        price_labels = [" ".join((words[words.index(price) - 1][4], price[4])) for price in prices]
        labels = ([active[4], sales[4], *price_labels,
                   " ".join(word[4] for word in words[words.index(ratio) - 1:words.index(ratio) + 1]),
                   " ".join(word[4] for word in words[words.index(list_label) - 2:words.index(list_label) + 1])]
                  if modern else [sales[4], *price_labels])
        groups.append({"metrics": metrics, "labels": labels, "anchors": anchors, "label_anchor": label_anchor})
    return groups


def four_group_row_tolerance(labels, page):
    """Keep row matching below half of the closest district-row spacing."""
    heights = sorted({label[1] for label in labels})
    spacing = min((right - left for left, right in zip(heights, heights[1:])), default=page.rect.height)
    return min(page.rect.height * 0.006, spacing * 0.49)


def calibrate_four_group_columns(groups, labels, words, page):
    """Calibrate right-aligned cells where adjacent headings overlap their columns."""
    tolerance = four_group_row_tolerance(labels, page)
    positions = sorted(
        word[2] for word in words if VALUE.fullmatch(word[4])
        and any(abs(word[1] - label[1]) <= tolerance for label in labels)
    )
    clusters = []
    for position in positions:
        if clusters and position - clusters[-1][0] <= page.rect.width * 0.015:
            clusters[-1].append(position)
        else:
            clusters.append([position])
    expected = sum(len(group["anchors"]) for group in groups)
    if len(clusters) != expected:
        raise ValueError("Cannot calibrate four-group property columns")
    anchors = [statistics.median(cluster) for cluster in clusters]
    index = 0
    for group in groups:
        for column, header in enumerate(group["anchors"]):
            if abs(anchors[index] - header) > page.rect.width * 0.035:
                raise ValueError("Property cells do not align with their column headings")
            group["anchors"][column] = anchors[index]
            index += 1


def split_merged_property_cells(page, word):
    """Split touching property cells only when source glyphs agree."""
    match = MERGED_PRICE_RATIO.fullmatch(word[4]) or MERGED_SALES_PRICE.fullmatch(word[4])
    if not match:
        return [word]
    raw = page.get_text("rawdict")
    chars = sorted(
        (char for block in raw["blocks"] for line in block.get("lines", [])
         for span in line["spans"] for char in span.get("chars", [])
         if abs(char["bbox"][1] - word[1]) < 0.15
         and char["bbox"][0] >= word[0] - 0.15 and char["bbox"][2] <= word[2] + 0.15),
        key=lambda char: char["bbox"][0],
    )
    if "".join(char["c"] for char in chars) != word[4]:
        raise ValueError("Ambiguous merged property-cell glyphs")
    split = len(match.group(1))
    result = []
    for text, part in ((match.group(1), chars[:split]), (match.group(2), chars[split:])):
        result.append((part[0]["bbox"][0], word[1], part[-1]["bbox"][2], word[3], text, *word[5:]))
    return result


def join_split_district_label(page, label, words):
    """Reassemble a district label only when adjacent glyphs share its text span."""
    if not re.fullmatch(r"[ECNW]\d", label[4], re.I):
        return label
    candidates = [
        word for word in words
        if word[5:7] == label[5:7] and 0 <= word[0] - label[2] <= 2
        and re.fullmatch(r"\d", word[4].strip())
    ]
    if len(candidates) != 1:
        return label
    suffix = candidates[0]
    combined = label[4] + suffix[4].strip()
    spans = [
        span for block in page.get_text("rawdict")["blocks"] for line in block.get("lines", [])
        for span in line["spans"]
        if abs(span["bbox"][0] - label[0]) < 0.2
        and abs(span["bbox"][1] - label[1]) < 0.2
        and label[2] <= span["bbox"][2]
        and suffix[2] <= span["bbox"][2] + 0.2
    ]
    if len(spans) != 1 or "".join("".join(char["c"] for char in spans[0]["chars"]).split()) != combined:
        return label
    return (label[0], label[1], suffix[2], max(label[3], suffix[3]), combined, *label[5:])


def six_column_values(page, raw_words, label, groups, group_index, tolerance, allow_estimates=False):
    """Read six independently located cells in their published column order."""
    group = groups[group_index]
    right_limit = (groups[group_index + 1]["label_anchor"]
                   if group_index + 1 < len(groups) else page.rect.width)
    cells = []
    merged_sales_price = False
    for word in raw_words:
        if (abs(word[1] - label[1]) <= tolerance and word[0] >= label[2]
                and word[2] < right_limit and (VALUE.fullmatch(word[4]) or MERGED_SALES_PRICE.fullmatch(word[4]))):
            merged_sales_price = merged_sales_price or bool(MERGED_SALES_PRICE.fullmatch(word[4]))
            cells.extend(split_merged_property_cells(page, word))
    cells.sort(key=lambda word: word[0])
    if merged_sales_price and len(cells) == 5:
        overlapping = [
            word for word in raw_words
            if abs(word[1] - label[1]) <= tolerance and label[0] <= word[0] < label[2]
            and label[2] - 1 <= word[2] <= cells[0][0] and VALUE.fullmatch(word[4])
        ]
        if len(overlapping) == 1:
            cells.insert(0, overlapping[0])
    if not cells:
        if any(abs(word[1] - label[1]) <= tolerance and word[0] >= label[2]
               and word[2] < right_limit and word[4].strip() for word in raw_words):
            raise ValueError("unrecognized text in missing property cells")
        return [None] * 6, None
    if (len(cells) == 7 and len({word[4] for word in cells}) == 1
            and cells[0][4].upper() in ("-", "–", "—", "N/A")
            and not any(
                abs(word[1] - label[1]) <= tolerance and word[0] >= label[2]
                and word[2] < right_limit and word[4].strip() and not VALUE.fullmatch(word[4])
                for word in raw_words
            )):
        return [cells[0][4]] * 6, None
    if (allow_estimates and len(cells) == 7 and re.fullmatch(r"[1-9]\d*", cells[0][4])
            and abs(cells[0][2] - group["anchors"][0]) <= page.rect.width * 0.05
            and len({word[4] for word in cells[1:]}) == 1
            and cells[1][4].upper() in ("-", "–", "—", "N/A")
            and not any(
                abs(word[1] - label[1]) <= tolerance and word[0] >= label[2]
                and word[2] < right_limit and word[4].strip() and not VALUE.fullmatch(word[4])
                for word in raw_words
            )):
        return [cells[0][4]] + [cells[1][4]] * 5, {
            "metric": "active_listings", "source_text": cells[0][4],
            "reason": "A lone count amid an extra unavailable marker is interpreted as active listings.",
            "requires_district_active_total": True,
        }
    if len(cells) == 7 and cells[-1][4] in ("-", "–", "—"):
        values = [word[4] for word in cells[:6]]
        if (re.fullmatch(r"[1-9]\d*", values[0]) and re.fullmatch(r"\d+", values[1])
                and re.fullmatch(r"\$[\d,]+", values[2]) and re.fullmatch(r"\$[\d,]+", values[3])
                and re.fullmatch(r"\d+(?:\.\d+)?", values[4]) and re.fullmatch(r"\d+", values[5])
                and abs(float(values[4]) - 100 * int(values[1]) / int(values[0])) <= 0.101
                and not any(
                    abs(word[1] - label[1]) <= tolerance and word[0] >= label[2]
                    and word[2] < right_limit and word[4].strip()
                    and not VALUE.fullmatch(word[4]) and not MERGED_SALES_PRICE.fullmatch(word[4])
                    for word in raw_words
                )):
            return values, None
    columns = [min(range(6), key=lambda index: abs(word[2] - group["anchors"][index])) for word in cells]
    missing_columns = []
    if 0 < len(cells) < 6 and columns == sorted(set(columns)):
        missing_columns = [index for index in range(6) if index not in columns]
    if len(cells) != 6 and not missing_columns:
        raise ValueError("missing or overlapping property cells")
    unknown = [
        word for word in raw_words
        if missing_columns and abs(word[1] - label[1]) <= tolerance and word[0] >= label[2]
        and word[2] < right_limit
        and min(range(6), key=lambda index: abs(word[2] - group["anchors"][index])) in missing_columns
        and word[4].strip() and not VALUE.fullmatch(word[4]) and not MERGED_SALES_PRICE.fullmatch(word[4])
    ]
    offsets = [
        word[2] - group["anchors"][index]
        for word, index in zip(cells, columns if missing_columns else range(6))
    ]
    misaligned = any(abs(offset) > page.rect.width * 0.05 for offset in offsets)
    if misaligned and len(cells) == 6:
        shift = statistics.median(offsets)
        max_shift = 0.075 if merged_sales_price else 0.035
        max_residual = 0.05 if merged_sales_price else 0.04
        if abs(shift) <= page.rect.width * max_shift and all(
            abs(offset - shift) <= page.rect.width * max_residual for offset in offsets
        ):
            misaligned = False
    if misaligned:
        nonblank = [word for word in cells if word[4].upper() not in ("-", "–", "—", "N/A")]
        if (allow_estimates and len(cells) == 6 and len(nonblank) == 1
                and re.fullmatch(r"[1-9]\d*", nonblank[0][4])
                and min(range(6), key=lambda index: abs(nonblank[0][2] - group["anchors"][index])) == 1
                and abs(nonblank[0][2] - group["anchors"][1]) <= page.rect.width * 0.05
                and len({word[4] for word in cells if word != nonblank[0]}) == 1
                and not any(
                    abs(word[1] - label[1]) <= tolerance and word[0] >= label[2]
                    and word[2] < right_limit and word[4].strip()
                    and not VALUE.fullmatch(word[4]) and not MERGED_SALES_PRICE.fullmatch(word[4])
                    for word in raw_words
                )):
            blank = next(word[4] for word in cells if word != nonblank[0])
            return [nonblank[0][4]] + [blank] * 5, {
                "metric": "active_listings", "source_text": nonblank[0][4],
                "reason": "A lone shifted count is interpreted as active listings because the price cells are unavailable.",
                "requires_district_active_total": True,
            }
        if (len(cells) == 6
                and (not nonblank or (
                    len(nonblank) == 1 and re.fullmatch(r"\d+", nonblank[0][4])
                    and min(range(6), key=lambda index: abs(nonblank[0][2] - group["anchors"][index])) == 0
                    and abs(nonblank[0][2] - group["anchors"][0]) <= page.rect.width * 0.05
                ))
                and not any(
                    abs(word[1] - label[1]) <= tolerance and word[0] >= label[2]
                    and word[2] < right_limit and word[4].strip()
                    and not VALUE.fullmatch(word[4]) and not MERGED_SALES_PRICE.fullmatch(word[4])
                    for word in raw_words
                )):
            markers = {word[4] for word in cells if word not in nonblank}
            blank = next(iter(markers)) if len(markers) == 1 else None
            return ([nonblank[0][4]] if nonblank else [blank]) + [blank] * 5, None
        raise ValueError("ambiguous property column positions")
    values = [None] * 6
    for index, word in zip(columns if missing_columns else range(6), cells):
        values[index] = word[4]
    integer = r"(?:\d+|\d{1,3}(?:,\d{3})+)"
    patterns = (integer, integer, r"\$[\d,]+", r"\$[\d,]+", integer + r"(?:\.\d+)?", integer)
    if any(value not in ("-", "–", "—", "N/A") and not re.fullmatch(pattern, value)
           for value, pattern in zip(values, patterns) if value is not None):
        raise ValueError("invalid property cell format")
    estimated = None
    if unknown:
        candidate = re.fullmatch(r"[A-Za-z]+(\d+)", unknown[0][4]) if len(unknown) == 1 else None
        sales = parse_value(values[1])
        ratio = parse_value(values[4])
        if (not allow_estimates or 0 not in missing_columns or candidate is None
                or min(range(6), key=lambda index: abs(unknown[0][2] - group["anchors"][index])) != 0
                or abs(unknown[0][2] - group["anchors"][0]) > page.rect.width * 0.05
                or not int(candidate.group(1)) or sales is None or ratio is None
                or abs(100 * sales / int(candidate.group(1)) - ratio) > 0.101):
            raise ValueError("unrecognized text in missing property cell")
        values[0] = candidate.group(1)
        estimated = {
            "metric": "active_listings", "source_text": unknown[0][4],
            "reason": "Numeric portion of malformed source text agrees with published sales and sales-to-active ratio.",
        }
    return values, estimated


def estimate_single_sale_median(values, raw_words, label, groups, group_index, tolerance):
    """Estimate a blank median from the published price of a single sale."""
    if values[2] is not None or parse_value(values[0]) != 1 or parse_value(values[1]) is None:
        return None
    for word in raw_words:
        if (abs(word[1] - label[1]) > tolerance or word[0] < label[2]
                or not word[4].strip() or VALUE.fullmatch(word[4])):
            continue
        nearest = min(
            ((g, c) for g, group in enumerate(groups) for c in range(len(group["anchors"]))),
            key=lambda pair: abs(word[2] - groups[pair[0]]["anchors"][pair[1]]),
        )
        if nearest == (group_index, 2):
            raise ValueError("unrecognized text in missing median price cell")
    values[2] = values[1]
    return {
        "metric": "median_price", "source_text": "(blank)",
        "reason": "A single sale has the same median and average price.",
    }


def is_redundant_unavailable_row(previous, label, raw_words, tolerance):
    """Identify a repeated source row containing only unavailable markers."""
    markers = ("-", "–", "—", "N/A")
    words = [
        word for word in raw_words
        if abs(word[1] - label[1]) <= tolerance and word[0] >= label[2] and word[4].strip()
    ]
    return bool(
        previous and all(value in markers for value in previous["values"])
        and len(words) >= len(previous["values"])
        and all(word[4].upper() in markers for word in words)
    )


def effective_location(row):
    """Return the inferred district when a source row has been reassigned."""
    return row.get("inferred_location", row["location"])


def infer_placeholder_district_labels(tables, district_tables):
    """Identify a mislabeled blank row between consecutive published districts."""
    district_labels = {row["location"] for table in district_tables for row in table["rows"]}
    for table in tables:
        rows = table["rows"]
        row_labels = {row["location"] for row in rows}
        for index, row in enumerate(rows):
            source = row["location"]
            if (source in district_labels or index == 0 or index == len(rows) - 1
                    or not all(value in ("-", "–", "—", "N/A") for value in row["values"])):
                continue
            previous, following = rows[index - 1]["location"], rows[index + 1]["location"]
            pattern = re.fullmatch(r"([ECNW]-?)(\d{1,2})", source, re.I)
            before = re.fullmatch(r"([ECNW]-?)(\d{1,2})", previous, re.I)
            after = re.fullmatch(r"([ECNW]-?)(\d{1,2})", following, re.I)
            if not pattern or not before or not after or not (pattern.group(1) == before.group(1) == after.group(1)):
                continue
            candidates = [
                label for label in district_labels - row_labels
                if (match := re.fullmatch(r"([ECNW]-?)(\d{1,2})", label, re.I))
                and match.group(1) == pattern.group(1)
                and int(before.group(2)) < int(match.group(2)) < int(after.group(2))
            ]
            if len(candidates) != 1:
                continue
            inferred = candidates[0]
            row["inferred_location"] = inferred
            row["location_estimate"] = {
                "source_label": source, "inferred_label": inferred,
                "reason": f"The blank row lies between {previous} and {following}; {inferred} is the only published district missing between them.",
            }


def infer_swapped_districts(tables, district_tables):
    """Infer unambiguous row swaps supported by both district totals and volumes."""
    district_totals = {}
    for table in district_tables:
        metrics = table["metrics"]
        if "sales" not in metrics or "dollar_volume" not in metrics:
            continue
        for row in table["rows"]:
            district_totals[row["location"]] = {
                metric: parse_value(row["values"][metrics.index(metric)]) if metric in metrics else None
                for metric in ("sales", "dollar_volume", "active_listings")
            }

    while True:
        totals = {}
        incomplete_volumes = set()
        for table in tables:
            metrics = table["metrics"]
            for row in table["rows"]:
                location = effective_location(row)
                total = totals.setdefault(location, {"sales": 0, "dollar_volume": 0, "active_listings": 0})
                sales = parse_value(row["values"][metrics.index("sales")])
                price = parse_value(row["values"][metrics.index("average_price")])
                active = (parse_value(row["values"][metrics.index("active_listings")])
                          if "active_listings" in metrics else None)
                total["sales"] += sales or 0
                total["active_listings"] += active or 0
                if sales and price is None:
                    incomplete_volumes.add(location)
                else:
                    total["dollar_volume"] += (sales or 0) * (price or 0)

        candidates = []
        for table in tables:
            metrics = table["metrics"]
            rows = table["rows"]
            for source in rows:
                sales = parse_value(source["values"][metrics.index("sales")])
                price = parse_value(source["values"][metrics.index("average_price")])
                source_location = source["location"]
                if ("inferred_location" in source or not sales or price is None
                        or source_location not in district_totals or source_location in incomplete_volumes):
                    continue
                for target in rows:
                    target_location = target["location"]
                    if ("inferred_location" in target or target_location == source_location
                            or target_location[0].upper() != source_location[0].upper()
                            or target_location not in district_totals or target_location in incomplete_volumes
                            or not all(value in ("-", "–", "—", "N/A") for value in target["values"])):
                        continue
                    source_district = district_totals[source_location]
                    target_district = district_totals[target_location]
                    if any(district[key] is None for district in (source_district, target_district)
                           for key in ("sales", "dollar_volume")):
                        continue
                    if (source_district["sales"] - totals[source_location]["sales"] != -sales
                            or target_district["sales"] - totals[target_location]["sales"] != sales):
                        continue
                    amount = sales * price
                    if any(
                        abs(district_totals[location]["dollar_volume"]
                            - (totals[location]["dollar_volume"] + change))
                        > district_totals[location]["sales"] / 2 + 1
                        for location, change in ((source_location, -amount), (target_location, amount))
                    ):
                        continue
                    if "active_listings" in metrics:
                        active = parse_value(source["values"][metrics.index("active_listings")])
                        if active is None or any(
                            district_totals[location]["active_listings"] is None
                            or district_totals[location]["active_listings"]
                            != totals[location]["active_listings"] + change
                            for location, change in ((source_location, -active), (target_location, active))
                        ):
                            continue
                    candidates.append((source, target))

        unambiguous = [
            (source, target) for source, target in candidates
            if sum(bool({source["location"], target["location"]}
                        & {other_source["location"], other_target["location"]})
                   for other_source, other_target in candidates) == 1
        ]
        if not unambiguous:
            return
        source, target = unambiguous[0]
        for row, inferred in ((source, target["location"]), (target, source["location"])):
            row["inferred_location"] = inferred
            row["location_estimate"] = {
                "source_label": row["location"], "inferred_label": inferred,
                "reason": "Swapping these source rows uniquely reconciles both districts' published sales and dollar volumes.",
            }


def validate_sales_totals(tables, district_tables, allow_estimates=False):
    """Validate property sales, allowing uniquely corroborated digit corrections."""
    sales_by_district = {}
    rows_by_district = {}
    for table in tables:
        sales_index = table["metrics"].index("sales")
        for row in table["rows"]:
            location = effective_location(row)
            raw_sales = row["values"][sales_index]
            sales = parse_value(raw_sales)
            if sales is not None and not sales.is_integer():
                raise ValueError(f"Invalid property sales count for {row['location']}")
            sales_by_district.setdefault(location, 0)
            rows_by_district.setdefault(location, []).append((table, row))
            if sales is not None:
                sales_by_district[location] += int(sales)

    district_sales = {}
    district_volumes = {}
    for table in district_tables:
        sales_index = table["metrics"].index("sales")
        for row in table["rows"]:
            district_sales[row["location"]] = parse_value(row["values"][sales_index])
            if "dollar_volume" in table["metrics"]:
                district_volumes[row["location"]] = parse_value(
                    row["values"][table["metrics"].index("dollar_volume")]
                )

    missing = district_sales.keys() - sales_by_district.keys()
    if missing:
        raise ValueError(f"Property tables omit districts: {', '.join(sorted(missing))}")
    for location, sales in sales_by_district.items():
        if location not in district_sales:
            if sales:
                raise ValueError(f"Property sales reported for missing district {location}")
        elif district_sales[location] is not None and sales != district_sales[location]:
            volume = district_volumes.get(location)
            rows = rows_by_district[location]
            if allow_estimates and volume is not None:
                delta = district_sales[location] - sales
                amounts = [
                    (parse_value(row["values"][table["metrics"].index("sales")]),
                     parse_value(row["values"][table["metrics"].index("average_price")]))
                    for table, row in rows
                ]
                if all(not count or price is not None for count, price in amounts):
                    current_volume = sum((count or 0) * (price or 0) for count, price in amounts)
                    candidates = []
                    for (table, row), (count, price) in zip(rows, amounts):
                        source = row["values"][table["metrics"].index("sales")]
                        if (count is None and (source is None or source in ("-", "–", "—", "N/A"))
                                and price is not None and delta > 0 and float(delta).is_integer()
                                and abs(volume - (current_volume + delta * price)) <= district_sales[location] / 2 + 1):
                            candidates.append((
                                table, row, source if source is not None else "(blank)", str(int(delta)),
                                "The missing sales count uniquely agrees with district sales and sales-weighted dollar volume.",
                            ))
                            continue
                        corrected = count + delta if count is not None else -1
                        if (not isinstance(source, str) or not source.isdigit() or corrected < 0
                                or not float(corrected).is_integer() or price is None):
                            continue
                        proposed = str(int(corrected))
                        longer, shorter = sorted((source, proposed), key=len, reverse=True)
                        if (len(longer) == len(shorter) + 1
                                and any(longer[:i] + longer[i + 1:] == shorter for i in range(len(longer)))
                                and abs(volume - (current_volume + delta * price)) <= district_sales[location] / 2 + 1):
                            candidates.append((
                                table, row, source, proposed,
                                "A one-digit correction uniquely agrees with district sales and sales-weighted dollar volume.",
                            ))
                    if len(candidates) == 1:
                        table, row, source, proposed, reason = candidates[0]
                        row["values"][table["metrics"].index("sales")] = proposed
                        row.setdefault("estimated_cells", []).append({
                            "metric": "sales", "source_text": source,
                            "reason": reason,
                        })
                        continue
                    if not candidates and abs(delta) == 1:
                        adjusted = []
                        for (table, row), (count, price) in zip(rows, amounts):
                            if (count is None or count <= 0 or price is None or price <= 0
                                    or count + delta <= 0 or row.get("estimated_cells")):
                                continue
                            corrected_count = count + delta
                            inferred = (volume - current_volume + count * price) / corrected_count
                            uncertainty = (district_sales[location] - corrected_count) / (2 * corrected_count)
                            low = Decimal(str(inferred - uncertainty)).quantize(Decimal("1"), rounding=ROUND_HALF_UP)
                            high = Decimal(str(inferred + uncertainty)).quantize(Decimal("1"), rounding=ROUND_HALF_UP)
                            if low == high and abs(float(low) - price) / price <= 0.0005:
                                adjusted.append((table, row, str(int(corrected_count)), str(low)))
                        if len(adjusted) == 1:
                            table, row, count, price = adjusted[0]
                            sales_index = table["metrics"].index("sales")
                            price_index = table["metrics"].index("average_price")
                            row.setdefault("estimated_cells", []).extend([
                                {
                                    "metric": "sales", "source_text": row["values"][sales_index],
                                    "reason": "Among reported price rows, this one-sale correction uniquely needs an average-price adjustment of at most 0.05%.",
                                },
                                {
                                    "metric": "average_price", "source_text": row["values"][price_index],
                                    "reason": "Recalculated from district dollar volume assuming the estimated one-sale correction.",
                                },
                            ])
                            row["values"][sales_index] = count
                            row["values"][price_index] = price
                            continue
            raise ValueError(f"Property sales do not match district total for {location}")


def validate_sales_volumes(tables, district_tables):
    """Cross-check sales-weighted prices with each published district volume."""
    volumes = {}
    counts = {}
    for table in tables:
        sales_index = table["metrics"].index("sales")
        price_index = table["metrics"].index("average_price")
        for row in table["rows"]:
            location = effective_location(row)
            sales = parse_value(row["values"][sales_index])
            if not sales:
                continue
            average = parse_value(row["values"][price_index])
            if average is None:
                raise ValueError(f"Missing average price for property sales in {location}")
            volumes[location] = volumes.get(location, 0) + sales * average
            counts[location] = counts.get(location, 0) + sales
    for table in district_tables:
        volume_index = table["metrics"].index("dollar_volume")
        for row in table["rows"]:
            volume = parse_value(row["values"][volume_index])
            location = row["location"]
            if volume is not None and abs(volume - volumes.get(location, 0)) > counts.get(location, 0) / 2 + 1:
                raise ValueError(f"Property prices do not match district volume for {location}")


def estimate_missing_property_row(tables, district_tables, location, property_code):
    """Estimate an absent property row from its district and the other property rows."""
    matching = [table for table in tables if table["property_code"] == property_code
                and any(row["location"][0] == location[0] for row in table["rows"])]
    districts = [(table, row) for table in district_tables for row in table["rows"]
                 if row["location"] == location]
    if len(matching) != 1 or len(districts) != 1:
        raise ValueError(f"Cannot identify missing property row for {location}")
    table = matching[0]
    district, district_row = districts[0]
    metrics = table["metrics"]
    required = ("active_listings", "sales", "average_price", "median_price",
                "legacy_sales_to_active_ratio", "average_sale_to_list_ratio")
    if tuple(metrics) != required or any(row["location"] == location for row in table["rows"]):
        raise ValueError(f"Cannot estimate property row for {location}")
    rows = [(other, row) for other in tables for row in other["rows"]
            if effective_location(row) == location]
    if len(rows) != len(PROPERTY_NAMES) - 1:
        raise ValueError(f"Incomplete supporting property rows for {location}")
    totals = {}
    for metric in ("active_listings", "sales", "dollar_volume"):
        if metric not in district["metrics"]:
            raise ValueError(f"Missing district {metric} for {location}")
        totals[metric] = parse_value(district_row["values"][district["metrics"].index(metric)])
        if totals[metric] is None:
            raise ValueError(f"Unavailable district {metric} for {location}")
    for other, row in rows:
        active = parse_value(row["values"][other["metrics"].index("active_listings")])
        sales = parse_value(row["values"][other["metrics"].index("sales")])
        price = parse_value(row["values"][other["metrics"].index("average_price")])
        if any(value is None for value in (active, sales, price)) and any(
            value is None for value in row["values"]
        ):
            raise ValueError(f"Unextractable supporting property cells for {location}")
        if sales and price is None:
            raise ValueError(f"Unavailable supporting property price for {location}")
        totals["active_listings"] -= active or 0
        totals["sales"] -= sales or 0
        totals["dollar_volume"] -= (sales or 0) * (price or 0)
    active, sales, volume = (totals[key] for key in ("active_listings", "sales", "dollar_volume"))
    if active <= 0 or sales <= 0 or volume <= 0 or not active.is_integer() or not sales.is_integer():
        raise ValueError(f"Invalid estimated property row for {location}")
    average = (Decimal(str(volume)) / Decimal(str(sales))).quantize(Decimal("1"), rounding=ROUND_HALF_UP)
    ratio = (Decimal(str(sales)) * 100 / Decimal(str(active))).quantize(Decimal("0.1"), rounding=ROUND_HALF_UP)
    reason = ("The property row is absent; estimated from the published district totals less the other "
              "property rows, assuming their dashes contribute zero. The average is approximate because "
              "the published property averages are rounded.")
    row = {
        "location": location, "synthetic_row": True, "source_page": district["page"],
        "values": [str(int(active)), str(int(sales)), str(average), None, str(ratio), None],
        "estimated_cells": [{"metric": metric, "source_text": "(row absent)", "reason": reason}
                            for metric in ("active_listings", "sales", "average_price",
                                           "legacy_sales_to_active_ratio")],
    }
    table["rows"].append(row)
    return [
        {"page": district["page"], "location": location, "property_label": table["property_label"],
         "metric": metric}
        for metric in ("median_price", "average_sale_to_list_ratio")
    ]


def property_derived_district_totals(tables, district_tables):
    """Calculate marked estimates where property rows disagree with district totals."""
    totals = {}
    for table in tables:
        metrics = table["metrics"]
        for row in table["rows"]:
            location = effective_location(row)
            total = totals.setdefault(location, {"sales": 0, "dollar_volume": 0, "active_listings": 0,
                                                  "active_complete": True})
            sales_raw = row["values"][metrics.index("sales")]
            price_raw = row["values"][metrics.index("average_price")]
            if sales_raw is None:
                raise ValueError(f"Unextractable property sales for {location}")
            sales, price = parse_value(sales_raw), parse_value(price_raw)
            if sales is not None and (sales < 0 or not sales.is_integer()):
                raise ValueError(f"Invalid property sales count for {location}")
            if sales and price is None:
                raise ValueError(f"Missing average price for property sales in {location}")
            total["sales"] += int(sales or 0)
            total["dollar_volume"] += int((sales or 0) * (price or 0))
            if "active_listings" in metrics:
                raw_active = row["values"][metrics.index("active_listings")]
                active = parse_value(raw_active)
                if active is not None and (active < 0 or not active.is_integer()):
                    raise ValueError(f"Invalid active listing count for {location}")
                if raw_active is None or (active is None and sales):
                    total["active_complete"] = False
                total["active_listings"] += int(active or 0)
    estimates = []
    for table in district_tables:
        metrics = table["metrics"]
        for row in table["rows"]:
            location = row["location"]
            if location not in totals:
                raise ValueError(f"Property tables omit district {location}")
            total = totals[location]
            published_sales = parse_value(row["values"][metrics.index("sales")])
            published_volume = parse_value(row["values"][metrics.index("dollar_volume")])
            sales_disagree = published_sales is not None and published_sales != total["sales"]
            volume_disagrees = (published_volume is not None
                                and abs(published_volume - total["dollar_volume"]) > total["sales"] / 2 + 1)
            keys = []
            if sales_disagree or volume_disagrees:
                keys.extend(["sales", "dollar_volume"])
                if total["sales"]:
                    total["average_price"] = str(
                        (Decimal(total["dollar_volume"]) / Decimal(total["sales"])).quantize(
                            Decimal("1"), rounding=ROUND_HALF_UP
                        )
                    )
                    keys.append("average_price")
            if "active_listings" in metrics and total["active_complete"]:
                published_active = parse_value(row["values"][metrics.index("active_listings")])
                if published_active is not None and published_active != total["active_listings"]:
                    keys.append("active_listings")
            for key in keys:
                source = row["values"][metrics.index(key)]
                estimates.append({
                    "location": location, "metric": key, "value": str(total[key]),
                    "published_value": source, "source_page": table["page"],
                    "reason": ("Calculated from the property rows; sales dashes and active-listing dashes "
                               "without sales are assumed to contribute zero. "
                               "Dollar volumes and averages are approximate because property averages are rounded."),
                })
    extra = totals.keys() - {row["location"] for table in district_tables for row in table["rows"]}
    if any(totals[location]["sales"] for location in extra):
        raise ValueError("Property sales reported for missing districts")
    return estimates


def validate_sales_ratios(tables, allow_estimates=False, district_tables=None):
    """Validate ratios and estimate discrepancies supported by district totals."""
    property_totals = {}
    estimated_counts = set()
    missing_active = {}
    for table in tables:
        if "active_listings" not in table["metrics"]:
            continue
        active_index = table["metrics"].index("active_listings")
        sales_index = table["metrics"].index("sales")
        for row in table["rows"]:
            location = effective_location(row)
            total = property_totals.setdefault(location, [0, 0])
            total[0] += parse_value(row["values"][active_index]) or 0
            total[1] += parse_value(row["values"][sales_index]) or 0
            if row["values"][active_index] is None:
                missing_active[location] = missing_active.get(location, 0) + 1
            if any(cell["metric"] in ("active_listings", "sales") for cell in row.get("estimated_cells", [])):
                estimated_counts.add(location)
    district_totals = {}
    for table in district_tables or []:
        if "active_listings" not in table["metrics"] or "sales" not in table["metrics"]:
            continue
        active_index = table["metrics"].index("active_listings")
        sales_index = table["metrics"].index("sales")
        for row in table["rows"]:
            district_totals[row["location"]] = [
                parse_value(row["values"][active_index]), parse_value(row["values"][sales_index])
            ]
    for table in tables:
        if "legacy_sales_to_active_ratio" not in table["metrics"]:
            continue
        active_index = table["metrics"].index("active_listings")
        sales_index = table["metrics"].index("sales")
        ratio_index = table["metrics"].index("legacy_sales_to_active_ratio")
        for row in table["rows"]:
            if any(cell.get("requires_district_active_total") for cell in row.get("estimated_cells", [])):
                location = effective_location(row)
                if (location not in district_totals or district_totals[location][0] is None
                        or property_totals[location][0] != district_totals[location][0]):
                    raise ValueError(f"Estimated active listings do not match district total for {location}")
            active = parse_value(row["values"][active_index])
            sales = parse_value(row["values"][sales_index])
            ratio = parse_value(row["values"][ratio_index])
            if active is not None and not active.is_integer():
                raise ValueError(f"Invalid active listing count for {row['location']}")
            if ratio is not None and (not active or sales is None or abs(ratio - 100 * sales / active) > 0.101):
                location = effective_location(row)
                if (allow_estimates and row["values"][active_index] is None and sales is not None
                        and missing_active.get(location) == 1 and location not in estimated_counts
                        and location in district_totals and district_totals[location][0] is not None):
                    candidate = district_totals[location][0] - property_totals[location][0]
                    if (candidate > 0 and candidate.is_integer()
                            and abs(ratio - 100 * sales / candidate) <= 0.051):
                        row["values"][active_index] = str(int(candidate))
                        row.setdefault("estimated_cells", []).append({
                            "metric": "active_listings", "source_text": "(blank)",
                            "reason": "The missing count is supported by the district active total and published sales-to-active ratio.",
                        })
                        estimated_counts.add(location)
                        continue
                source = row["values"][active_index]
                if allow_estimates and isinstance(source, str) and source.isdigit() and sales is not None:
                    candidates = {
                        int(source[:position] + digit + source[position:])
                        for position in range(len(source) + 1)
                        for digit in "0123456789"
                    }
                    candidates = {
                        candidate for candidate in candidates if candidate
                        and abs(ratio - 100 * sales / candidate) <= 0.051
                    }
                    if len(candidates) == 1:
                        candidate = candidates.pop()
                        row["values"][active_index] = str(candidate)
                        row.setdefault("estimated_cells", []).append({
                            "metric": "active_listings", "source_text": source,
                            "reason": "Interpreting the source count as missing one digit yields the unique count consistent with published sales and ratio.",
                        })
                        estimated_counts.add(location)
                        continue
                if (allow_estimates and active and sales is not None
                        and location in district_totals
                        and location not in estimated_counts
                        and property_totals[location] == district_totals[location]):
                    estimated_ratio = (Decimal(str(sales)) * 100 / Decimal(str(active))).quantize(
                        Decimal("0.1"), rounding=ROUND_HALF_UP
                    )
                    source_ratio = row["values"][ratio_index]
                    row["values"][ratio_index] = str(estimated_ratio)
                    row.setdefault("estimated_cells", []).append({
                        "metric": "legacy_sales_to_active_ratio", "source_text": source_ratio,
                        "reason": "Recalculated from published counts corroborated by the district active and sales totals.",
                    })
                    continue
                raise ValueError(f"Property sales-to-active ratio conflicts with counts for {row['location']}")


def extract_tables(path, year, month, allow_estimates=False, correct_district_totals=False):
    """Extract each property type and district from its source page."""
    if correct_district_totals and not allow_estimates:
        raise ValueError("Correcting district totals requires estimates to be enabled")
    document = open_report(path, year, month)
    if len(document) >= 24:
        raise ValueError("This extractor supports only the older district layout")
    tables = []
    unavailable_cells = []
    seen = set()
    region_types = {}
    for page_index, page in enumerate(document):
        rows = words_by_row(page)
        raw_words = page.get_text("words")
        for heading_index, heading_row in enumerate(rows):
            titles = headings(heading_row)
            if not titles:
                continue
            header_index = next((index for index in range(heading_index + 1, min(heading_index + 5, len(rows)))
                                 if column_groups(rows[index], len(titles)) is not None), None)
            if header_index is None:
                continue
            groups = column_groups(rows[header_index], len(titles))
            start_y = rows[header_index][0][1]
            end_y = next((row[0][1] for row in rows[header_index + 1:]
                          if any(word[4].casefold() == "sales" for word in row)
                          and sum(word[4].casefold() == "price" for word in row) >= 2), page.rect.height)
            labels = [
                join_split_district_label(page, word, raw_words)
                for word in raw_words if DISTRICT.fullmatch(word[4]) and start_y < word[1] < end_y
            ]
            if not labels:
                raise ValueError(f"Page {page_index + 1}: property table has no district rows")
            four_groups = len(groups) == 4 and all(group["label_anchor"] is None for group in groups)
            if four_groups:
                calibrate_four_group_columns(groups, labels, raw_words, page)
            row_tolerance = four_group_row_tolerance(labels, page) if four_groups else page.rect.height * 0.004
            for group_index, ((code, title), group) in enumerate(zip(titles, groups)):
                table_rows = []
                group_labels = labels if group["label_anchor"] is None else [
                    label for label in labels
                    if min(range(len(groups)), key=lambda index: abs(label[0] - groups[index]["label_anchor"])) == group_index
                ]
                for label in group_labels:
                    identity = (label[4], code)
                    if identity in seen:
                        previous = next((row for row in table_rows if row["location"] == label[4]), None)
                        if (group["label_anchor"] is None and not four_groups
                                and is_redundant_unavailable_row(previous, label, raw_words, row_tolerance)):
                            continue
                        raise ValueError(f"Page {page_index + 1}: duplicate property row {label[4]} {title}")
                    seen.add(identity)
                    if group["label_anchor"] is not None:
                        try:
                            values, estimated = six_column_values(
                                page, raw_words, label, groups, group_index, row_tolerance, allow_estimates
                            )
                        except ValueError as exc:
                            raise ValueError(f"Page {page_index + 1}, {label[4]} {title}: {exc}") from exc
                        unavailable_cells.extend({
                            "page": page_index + 1, "location": label[4],
                            "property_label": title, "metric": group["metrics"][index],
                        } for index, value in enumerate(values) if value is None)
                        row = {"location": label[4], "values": values}
                        if estimated:
                            row["estimated_cells"] = [estimated]
                        table_rows.append(row)
                        region_types.setdefault(label[4][0].upper(), {}).setdefault(code, set()).add(label[4])
                        continue
                    values = [None] * len(group["anchors"])
                    duplicate_markers = []
                    for word in raw_words:
                        if abs(word[1] - label[1]) > row_tolerance or not VALUE.fullmatch(word[4]):
                            continue
                        if four_groups and min(labels, key=lambda item: abs(word[1] - item[1])) != label:
                            continue
                        nearest_group, nearest_column = min(
                            ((g, c) for g, item in enumerate(groups) for c in range(len(item["anchors"]))),
                            key=lambda pair: abs(word[2] - groups[pair[0]]["anchors"][pair[1]]),
                        )
                        if nearest_group != group_index:
                            continue
                        if abs(word[2] - group["anchors"][nearest_column]) > page.rect.width * 0.035:
                            continue
                        if values[nearest_column] is not None:
                            if (four_groups and word[4] == values[nearest_column]
                                    and word[4].upper() in ("-", "–", "—", "N/A")):
                                duplicate_markers.append(word[4])
                                continue
                            raise ValueError(f"Page {page_index + 1}: overlapping property cells for {label[4]} {title}")
                        values[nearest_column] = word[4]
                    if duplicate_markers:
                        missing = [index for index, value in enumerate(values) if value is None]
                        markers = {value for value in values if value is not None} | set(duplicate_markers)
                        unknown = [
                            word for word in raw_words
                            if abs(word[1] - label[1]) <= row_tolerance and word[0] >= label[2]
                            and word[4].strip() and not VALUE.fullmatch(word[4])
                            and min(
                                range(len(groups)),
                                key=lambda g: min(abs(word[2] - anchor) for anchor in groups[g]["anchors"]),
                            ) == group_index
                        ]
                        if len(missing) != len(duplicate_markers) or len(markers) != 1 or unknown:
                            raise ValueError(f"Page {page_index + 1}: overlapping property cells for {label[4]} {title}")
                        for index in missing:
                            values[index] = duplicate_markers.pop()
                    estimated = (estimate_single_sale_median(
                        values, raw_words, label, groups, group_index, row_tolerance
                    ) if allow_estimates and not four_groups else None)
                    if any(value is None for value in values):
                        if not four_groups:
                            raise ValueError(f"Page {page_index + 1}: missing property cell for {label[4]} {title}")
                        unavailable_cells.extend({
                            "page": page_index + 1, "location": label[4],
                            "property_label": title, "metric": group["metrics"][index],
                        } for index, value in enumerate(values) if value is None)
                    row = {"location": label[4], "values": values}
                    if estimated:
                        row["estimated_cells"] = [estimated]
                    table_rows.append(row)
                    region_types.setdefault(label[4][0].upper(), {}).setdefault(code, set()).add(label[4])
                if not table_rows:
                    raise ValueError(f"Page {page_index + 1}: no rows for property type {title}")
                tables.append({"page": page_index + 1, "property_code": code, "property_label": title,
                               "metrics": group["metrics"], "metric_labels": group["labels"], "rows": table_rows})
    expected_types = {code for code, _ in PROPERTY_NAMES}
    if set(region_types) != REGIONS:
        raise ValueError("Incomplete property breakdown region coverage")
    district_tables = extract_district_tables(path, year, month)["tables"]
    if allow_estimates:
        infer_placeholder_district_labels(tables, district_tables)
    if correct_district_totals and (year, month) == (2006, 1):
        unavailable_cells.extend(estimate_missing_property_row(tables, district_tables, "W29", "detached"))
    district_labels = {row["location"] for table in district_tables for row in table["rows"]}
    effective_types = {}
    for table in tables:
        for row in table["rows"]:
            location = effective_location(row)
            effective_types.setdefault(location[0].upper(), {}).setdefault(table["property_code"], set()).add(location)
            if (location not in district_labels
                    and any(value is not None and value.upper() not in ("-", "–", "—", "N/A")
                            for value in row["values"])):
                raise ValueError(f"Property values reported for missing district {location}")
    for region, types in effective_types.items():
        if set(types) != expected_types:
            raise ValueError(f"Incomplete property breakdown types for region {region}")
        if len({frozenset(locations & district_labels) for locations in types.values()}) != 1:
            raise ValueError(f"Inconsistent property breakdown district coverage for region {region}")
    if allow_estimates:
        infer_swapped_districts(tables, district_tables)
    if correct_district_totals:
        corrected_totals = property_derived_district_totals(tables, district_tables)
    else:
        validate_sales_totals(tables, district_tables, allow_estimates)
        validate_sales_volumes(tables, district_tables)
        corrected_totals = []
    validate_sales_ratios(tables, allow_estimates, district_tables)
    estimated_keys = {
        (table["page"], row["location"], table["property_label"], cell["metric"])
        for table in tables for row in table["rows"] for cell in row.get("estimated_cells", [])
    }
    unavailable_cells = [
        cell for cell in unavailable_cells
        if (cell["page"], cell["location"], cell["property_label"], cell["metric"]) not in estimated_keys
    ]
    return {"tables": tables, "unavailable_cells": unavailable_cells, "corrected_district_totals": corrected_totals}


def main():
    fitz.TOOLS.mupdf_display_errors(False)
    fitz.TOOLS.mupdf_display_warnings(False)
    parser = argparse.ArgumentParser()
    parser.add_argument("pdf")
    parser.add_argument("year", type=int)
    parser.add_argument("month", type=int, choices=range(1, 13))
    parser.add_argument("--allow-estimates", action="store_true")
    parser.add_argument("--correct-district-totals", action="store_true")
    args = parser.parse_args()
    try:
        print(json.dumps(extract_tables(args.pdf, args.year, args.month, args.allow_estimates,
                                        args.correct_district_totals)))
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
