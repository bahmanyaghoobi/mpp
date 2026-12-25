#!/usr/bin/env python3
"""Extract dated economic indicators and mortgage rates from TRREB reports."""

import argparse
import calendar
import json
import re
import sys

from extract_trreb_historical_tables import table_rows
from extract_trreb_property_tables import open_report


MONTHS = {name.casefold(): index for index, name in enumerate(calendar.month_name) if name}
PERCENT = re.compile(r"^-?\d+(?:\.\d+)?%$")
INDICATORS = [
    ("gdp", ("real", "gdp", "growth")),
    ("employment", ("toronto", "employment", "growth")),
    ("unemployment", ("toronto", "unemployment", "rate")),
    ("inflation", ("inflation", "cpi", "growth")),
    ("overnight_rate", ("bank", "canada", "overnight", "rate")),
    ("prime_rate", ("prime", "rate")),
    ("mortgage", ("mortgage", "rates")),
]


def observation_warnings(observations, year, month):
    """Flag source periods unusually far from the report's month."""
    warnings = []
    report_index = year * 12 + month
    for observation in observations:
        difference = report_index - (observation["year"] * 12 + observation["month"])
        if difference < 0:
            warnings.append(f"{observation['code']}: source reference period is after the report month")
        elif difference > 12:
            warnings.append(f"{observation['code']}: source reference period is more than 12 months before the report month")
    return warnings


def extract_legacy_tables(page, year, month):
    """Extract the dated economic panel used in 2011–2019 reports."""
    words = [
        word for word in page.get_text("words")
        if page.rect.width * 0.035 < word[0] < page.rect.width * 0.22
        and page.rect.height * 0.18 < word[1] < page.rect.height * 0.69
    ]
    mortgage_headings = [word for word in words if word[4].casefold() == "mortgage"]
    if len(mortgage_headings) != 1:
        raise ValueError("Page 1: missing or duplicate mortgage heading")
    mortgage_y = mortgage_headings[0][1]
    period_pattern = re.compile(
        rf"({'|'.join(calendar.month_name[1:])}|Q[1-4])(\d{{4}})?", re.I
    )
    dates = sorted(
        (word for word in words if word[1] < mortgage_y - 3 and period_pattern.fullmatch(word[4])),
        key=lambda word: word[1],
    )
    if len(dates) != len(INDICATORS) - 1:
        raise ValueError("Page 1: missing or duplicate dated economic observations")

    extracted = []
    previous_y = page.rect.height * 0.18
    for (code, expected), date in zip(INDICATORS[:-1], dates):
        y = date[1]
        heading = [
            word for word in words if previous_y < word[1] < y - 4
            and word[4].casefold() not in ("i", "ii", "iii", "iv")
        ]
        heading_rows = []
        for word in sorted(heading, key=lambda word: (word[1], word[0])):
            if heading_rows and abs(heading_rows[-1][0][1] - word[1]) < 3.5:
                heading_rows[-1].append(word)
            else:
                heading_rows.append([word])
        label = " ".join(word[4] for row in heading_rows for word in sorted(row, key=lambda word: word[0]))
        if not all(token in label.casefold() for token in expected):
            raise ValueError(f"Page 1 {code}: unexpected indicator heading")
        nearby = [word[4] for word in words if abs(word[1] - y) < 5 and word[1] < mortgage_y - 2]
        years = [token for token in nearby if re.fullmatch(r"\d{4}", token)]
        period_match = period_pattern.fullmatch(date[4])
        if period_match is None:
            raise ValueError(f"Page 1 {code}: invalid observation period")
        if period_match.group(2):
            years.append(period_match.group(2))
        percentages = [token for token in nearby if re.fullmatch(r"(?:-?\d+(?:\.\d+)?%|\(\d+(?:\.\d+)?%\))", token)]
        if len(years) != 1 or len(percentages) != 1:
            raise ValueError(f"Page 1 {code}: ambiguous observation")
        raw_value = percentages[0]
        value = f"-{raw_value[1:-1]}" if raw_value.startswith("(") else raw_value
        period = period_match.group(1)
        is_quarter = bool(re.fullmatch(r"Q[1-4]", period, re.I))
        if is_quarter != (code == "gdp"):
            raise ValueError(f"Page 1 {code}: unexpected observation period")
        extracted.append({
            "code": code, "label": label, "year": int(years[0]),
            "month": (int(period[1]) - 1) * 3 + 1 if is_quarter else MONTHS[period.casefold()],
            "period_type": "quarterly" if is_quarter else "monthly",
            "term_months": None, "value": value, "source_value": raw_value,
            "seasonal_adjustment": "seasonally_adjusted" if code == "unemployment" and "(sa)" in label.casefold() else None,
        })
        previous_y = y + 5

    heading_words = [word[4] for word in words if abs(word[1] - mortgage_y) < 4]
    abbreviated_months = {name.casefold(): index for index, name in enumerate(calendar.month_abbr) if name}
    abbreviated_months["sept"] = 9
    mortgage_months = set()
    mortgage_years = set()
    for token in heading_words:
        month_match = re.fullmatch(r"\(?([A-Za-z]+)\.?", token)
        if month_match:
            name = month_match.group(1).casefold()
            if name in MONTHS:
                mortgage_months.add(MONTHS[name])
            elif name in abbreviated_months:
                mortgage_months.add(abbreviated_months[name])
        year_match = re.fullmatch(r"(\d{4})\)?(?:i{1,3}|iv)?", token, re.I)
        if year_match:
            mortgage_years.add(int(year_match.group(1)))
    if len(mortgage_months) != 1 or len(mortgage_years) != 1:
        raise ValueError("Page 1 mortgage: ambiguous rate reference month")
    terms = {}
    for term in ("1", "3", "5"):
        candidates = [
            word for word in words if word[4] == term and mortgage_y + 3 < word[1] < mortgage_y + 75
        ]
        if not candidates or any(abs(word[1] - candidates[0][1]) >= 2 for word in candidates):
            raise ValueError("Page 1 mortgage: missing or duplicate fixed-rate term")
        nearby = [word[4] for word in words if abs(word[1] - candidates[0][1]) < 4]
        percentages = [token for token in nearby if PERCENT.fullmatch(token)]
        if not any(token.casefold() == "year" for token in nearby) or len(percentages) != 1:
            raise ValueError("Page 1 mortgage: ambiguous fixed-rate observation")
        terms[term] = percentages[0]
    for term, value in terms.items():
        extracted.append({
            "code": "mortgage_fixed_rate", "label": f"Mortgage Rates {term} Year",
            "year": next(iter(mortgage_years)), "month": next(iter(mortgage_months)),
            "period_type": "monthly", "term_months": int(term) * 12,
            "value": value, "source_value": value, "seasonal_adjustment": None,
        })
    warnings = observation_warnings(extracted, year, month)
    return {"page": 1, "heading": "Economic Indicators", "observations": extracted, "warnings": warnings}


def extract_tables(path, year, month):
    if (year, month) < (2011, 7):
        raise ValueError("Page 1: historical economic indicator layout is not supported")
    document = open_report(path, year, month)
    page = document[0]
    if year < 2020:
        return extract_legacy_tables(page, year, month)
    rows = table_rows(page, 0.23)
    raw_words = page.get_text("words")
    headings = []
    for row in rows:
        raw = " ".join(word[4] for word in row)
        lower = raw.casefold()
        for code, words in INDICATORS:
            if all(word in lower for word in words):
                tokens = []
                for word in row:
                    token = word[4]
                    if code != "mortgage" and token in ("Month", "Year", "Qtr", "Quarter", "EI", "Perc", "1", "2"):
                        continue
                    if not tokens or token != tokens[-1]:
                        tokens.append(token)
                headings.append((code, row[0][1], " ".join(tokens)))
    if [heading[0] for heading in headings] != [indicator[0] for indicator in INDICATORS]:
        raise ValueError("Page 1: missing, duplicate or unrecognized indicator headings")

    extracted = []
    for index, (code, y, label) in enumerate(headings[:-1]):
        upper = headings[index + 1][1]
        section_words = [word for word in raw_words if y < word[1] < upper - page.rect.height * 0.006
                         and word[0] / page.rect.width < 0.23]
        periods = [word for word in section_words
                   if word[4].casefold() in MONTHS or re.fullmatch(r"Q[1-4]", word[4], re.I)]
        percentages = [word for word in section_words if PERCENT.fullmatch(word[4])]
        if len(periods) != 1 or len(percentages) != 1:
            raise ValueError(f"Page 1 {code}: ambiguous observation")
        period_word, value_word = periods[0], percentages[0]
        years = [
            word[4] for word in section_words
            if period_word[0] < word[0] < value_word[0]
            and abs(word[1] - period_word[1]) <= page.rect.height * 0.006
            and re.fullmatch(r"\d{4}", word[4])
        ]
        if abs(value_word[1] - period_word[1]) > page.rect.height * 0.006 or len(years) != 1:
            raise ValueError(f"Page 1 {code}: missing or ambiguous observation year or value")
        period, observation_year, value = period_word[4], int(years[0]), value_word[4]
        is_quarter = bool(re.fullmatch(r"Q[1-4]", period, re.I))
        if is_quarter != (code == "gdp"):
            raise ValueError(f"Page 1 {code}: unexpected observation period")
        extracted.append({
            "code": code, "label": label, "year": observation_year,
            "month": (int(period[1]) - 1) * 3 + 1 if is_quarter else MONTHS[period.casefold()],
            "period_type": "quarterly" if is_quarter else "monthly",
            "term_months": None, "value": value,
            "seasonal_adjustment": "seasonally_adjusted" if code == "unemployment" and "(sa)" in label.casefold() else None,
        })

    _, mortgage_y, mortgage_label = headings[-1]
    date_match = re.search(
        rf"\b({'|'.join(calendar.month_name[1:])})\s+(\d{{4}})\b", mortgage_label, re.I
    )
    if not date_match:
        raise ValueError("Page 1 mortgage: missing rate reference month")
    mortgage_month = MONTHS[date_match.group(1).casefold()]
    mortgage_year = int(date_match.group(2))
    terms = {}
    for row in rows:
        if row[0][1] <= mortgage_y or row[0][1] > mortgage_y + page.rect.height * 0.15:
            continue
        tokens = [word[4] for word in row]
        if len(tokens) < 3 or tokens[0] not in ("1", "3", "5") or tokens[1].casefold() != "year":
            continue
        values = [token for token in tokens if PERCENT.fullmatch(token)]
        if len(values) != 1 or tokens[0] in terms:
            raise ValueError("Page 1 mortgage: ambiguous rate")
        terms[tokens[0]] = values[0]
    if set(terms) != {"1", "3", "5"}:
        raise ValueError("Page 1 mortgage: missing fixed-rate terms")
    for term, value in terms.items():
        extracted.append({
            "code": "mortgage_fixed_rate", "label": f"Mortgage Rates {term} Year",
            "year": mortgage_year, "month": mortgage_month, "period_type": "monthly",
            "term_months": int(term) * 12, "value": value, "seasonal_adjustment": None,
        })
    warnings = observation_warnings(extracted, year, month)
    return {"page": 1, "heading": "Economic Indicators", "observations": extracted, "warnings": warnings}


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
