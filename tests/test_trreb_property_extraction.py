import importlib.util
import tempfile
import unittest
from pathlib import Path
from unittest.mock import Mock, patch

import fitz


ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location(
    "trreb_property_extraction", ROOT / "scripts" / "extract_trreb_property_tables.py"
)
extractor = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(extractor)

TITLES = [
    "Detached",
    "Semi-Detached",
    "Att/Row/Townhouse",
    "Condo Townhouse",
    "Condo Apartment",
    "Link",
    "Co-Op Apartment",
    "Detached Condo",
    "Co-Ownership Apartment",
]
RIGHT_EDGES = [200, 300, 400, 500, 600, 700, 800, 900]


def insert_right(page, right, y, text):
    page.insert_text((right - fitz.get_text_length(text, fontsize=9), y), text, fontsize=9)


def make_report(path, wrong_header=False, wrong_average=False, historic_sales_label=False, wrong_title=False, historic=False,
                all_home=False, historic_title_variants=False):
    document = fitz.open()
    historic_titles = [
        "Detached Houses", "Semi-Detached Houses", "Condominium Townhouses",
        "Condominium Apartment", "Link", "Attached/Row/Townhouse",
        "Co-Op Apartment", "Detached Condominium", "Co-Ownership Apartment",
    ]
    for index in range(27 if historic else 24):
        page = document.new_page(width=1000, height=1000)
        if index == 0:
            page.insert_text((20, 40), "November 2015" if historic else "Market Watch November 2026")
        if historic and index == 26:
            page.insert_text((20, 40), "Market Watch, November 2015")
        if all_home and index in (2, 3, 4, 5):
            monthly = index < 4
            page.insert_text((20, 40), "All Home Types, " + ("November 2026" if monthly else "Year-to-Date 2026"))
            metrics = ["Sales", "Dollar", "Average Price", "Median", "New"]
            values = ["2", "$200,000", "$100,000", "$100,000", "4"]
            if monthly:
                metrics += ["SNLR", "Active", "Inv"]
                values += ["50%", "6", "1.5"]
            metrics += ["SP/LP", "LDOM", "PDOM"]
            values += ["98%", "25", "35"]
            positions = [180 + 80 * i for i in range(len(metrics))]
            for position, header in zip(positions, metrics):
                insert_right(page, position, 80, header)
            for number in range(26):
                y = 110 + number * 25
                page.insert_text((20, y), f"Location {chr(65 + number)}", fontsize=9)
                for position, value in zip(positions, values):
                    insert_right(page, position, y, value)
        if index < 6 or index >= 24:
            continue
        titles = historic_titles if historic else TITLES
        title = "Semi-Detached" if wrong_title and index == 6 else titles[(index - 6) // 2]
        if historic_title_variants and title == "Condominium Apartment":
            title = "Condominium Apartments"
        if historic_title_variants:
            title = title.replace(" ", "\u00a0")
        page.insert_text((200, 40), f"{title}, November {2015 if historic else 2026}")
        headers = ["Sales", "Dollar", "Average", "Median", "New", "Active", "SP/LP", "LDOM"]
        if historic:
            headers = ["Sales1", "Dollar", "Average", "Median", "New", "Active", "SP/LP4", "DOM5"]
        if historic_sales_label:
            headers[0] = "Number of Sales"
        if wrong_header and index == 8:
            headers[5] = "Unknown"
        right_edges = [260, 350, 440, 530, 620, 710, 800, 890] if historic else RIGHT_EDGES
        for right, header in zip(right_edges, headers):
            insert_right(page, right, 80, header)
        for number in range(26):
            y = 110 + number * 25
            label = ("Bradford West Gwillimbury" if historic and number == 0 else
                     f"Location {chr(65 + number)}" if all_home else f"Location {number}")
            page.insert_text((110 if historic else 20, y), label, fontsize=9)
            cells = ["2", "$200,000", "$100,000", "$100,000", "4", "6", "98%", "25"]
            if number == 25:
                cells = ["0", None, None, None, "0", "3", None, None]
            if wrong_average and index == 6 and number == 1:
                cells[2] = "$90,000"
            for right, cell in zip(right_edges, cells):
                if cell is not None:
                    insert_right(page, right, y, cell)
    document.save(path)
    document.close()


def make_price_report(path, incorrect_row_total=False, incorrect_summary=False):
    make_report(path, historic=True)
    document = fitz.open(path)
    page = document[1]
    headers = ("Price Range Detached Semi-Detached Att/Row/Twnhouse Condo Townhouse "
               "Condo Apt Link Co-Op Apt Det Condo Co-Ownership Apt Total")
    for offset, title in ((0, "November 2015"), (400, "Year-to-Date 2015")):
        page.insert_text((20, 40 + offset), f"Sales by Price Range and House Type {title}", fontsize=9)
        page.insert_text((20, 80 + offset), headers, fontsize=9)
        rows = [
            ("$0 to $99,999", ["1", "0", "0", "0", "0", "0", "0", "0", "0",
                                "2" if incorrect_row_total else "1"]),
            ("$100,000+", ["2", "3", "0", "0", "0", "0", "0", "0", None, "5"]),
            ("Total Sales", ["4" if incorrect_summary else "3", "3", "0", "0", "0", "0", "0", "0", "0",
                             "7" if incorrect_summary else "6"]),
            ("Share of Total Sales", ["50%", "50%", "0%", "0%", "0%", "0%", "0%", "0%", "0%", "100%"]),
            ("Average Price", ["$150,000"] * 10),
        ]
        for index, (label, values) in enumerate(rows):
            y = 120 + offset + index * 25
            page.insert_text((20, y), label, fontsize=9)
            for col, value in enumerate(values):
                if value is not None:
                    insert_right(page, 180 + col * 80, y, value)
    output = path.with_name("price-range.pdf")
    document.save(output)
    document.close()
    return output


def make_history_report(path, duplicate_summary=False):
    make_report(path, historic=True)
    document = fitz.open(path)
    page = document[26]
    page.insert_text((20, 70), "Historic Annual Statistics", fontsize=9)
    for index, year in enumerate(range(2009, 2014)):
        y = 95 + index * 15
        page.insert_text((20, y), str(year), fontsize=9)
        insert_right(page, 140, y, "1,000")
        insert_right(page, 220, y, "$500,000")
    for year, offset in ((2014, 0), (2015, 400)):
        page.insert_text((20, 200 + offset), f"Monthly Statistics {year}", fontsize=9)
        for index, name in enumerate(("January", "February", "March", "April", "May", "June", "July",
                                      "August", "September", "October", "November", "December")):
            y = 230 + offset + index * 15
            page.insert_text((20, y), name, fontsize=9)
            value = "-" if year == 2015 and index == 11 else "1,000"
            price = "-" if value == "-" else "$500,000"
            insert_right(page, 140, y, value)
            insert_right(page, 220, y, price)
        label = "Year to Date" if year == 2015 else "Annual"
        y = 410 + offset
        page.insert_text((20, y), label, fontsize=9)
        insert_right(page, 140, y, "11,000")
        insert_right(page, 220, y, "$500,000")
        if duplicate_summary and year == 2015:
            insert_right(page, 220, y, "$501,000")
    output = path.with_name("history.pdf")
    document.save(output)
    document.close()
    return output


def make_economic_report(path, mortgage_date="October 2026", split_inflation_year=False, inflation_year="2026"):
    make_report(path)
    document = fitz.open(path)
    page = document[0]
    indicators = [
        ("Real GDP Growth", "Q2 2026", "3.3%"),
        ("Toronto Employment Growth", "September 2026", "2.1%"),
        ("Toronto Unemployment Rate (SA)", "September 2026", "6.9%"),
        ("Inflation (Yr./Yr. CPI Growth)", "September 2026", "3.1%"),
        ("Bank of Canada Overnight Rate", "October 2026", "2.5%"),
        ("Prime Rate", "October 2026", "4.5%"),
    ]
    for index, (heading, period, value) in enumerate(indicators):
        y = 100 + index * 60
        page.insert_text((20, y), heading, fontsize=9)
        if split_inflation_year and index == 3:
            page.insert_text((20, y + 20), "September", fontsize=9)
            page.insert_text((90, y + 25), inflation_year, fontsize=9)
        else:
            page.insert_text((20, y + 20), period, fontsize=9)
        page.insert_text((160, y + (25 if split_inflation_year and index == 3 else 20)), value, fontsize=9)
    page.insert_text((20, 460), f"Mortgage Rates {mortgage_date}", fontsize=9)
    for index, (term, value) in enumerate((("1", "5.49%"), ("3", "6.05%"), ("5", "6.19%"))):
        page.insert_text((20, 480 + index * 20), f"{term} Year", fontsize=9)
        page.insert_text((160, 480 + index * 20), value, fontsize=9)
    output = path.with_name("economic.pdf")
    document.save(output)
    document.close()
    return output


def make_legacy_economic_page(ambiguous_value=False, mortgage_heading="Mortgage Rates January 2017",
                              joined_observation_date=False):
    document = fitz.open()
    page = document.new_page(width=792, height=612)
    headings = [
        "Real GDP Growth", "Toronto Employment Growth", "Toronto Unemployment Rate",
        "Inflation Rate (Yr./Yr. CPI Growth)", "Bank of Canada Overnight Rate", "Prime Rate",
    ]
    periods = ["Q3 2016", "December 2016", "December 2016", "December 2016",
               "January 2017", "January 2017"]
    if joined_observation_date:
        periods[1] = "December2016"
    values = ["3.5%", "(0.4%)", "6.8%", "1.5%", "0.50%", "2.70%"]
    for index, (heading, period, value) in enumerate(zip(headings, periods, values)):
        y = 130 + index * 38
        page.insert_text((45, y), heading, fontsize=8)
        page.insert_text((45, y + 15), period, fontsize=8)
        page.insert_text((160, y + 15), value, fontsize=8)
        if ambiguous_value and index == 1:
            page.insert_text((165, y + 15), "0.4%", fontsize=8)
    page.insert_text((45, 360), mortgage_heading, fontsize=8)
    for index, (term, value) in enumerate((("1", "3.14%"), ("3", "3.39%"), ("5", "4.64%"))):
        y = 372 + index * 12
        page.insert_text((47, y), f"{term} Year", fontsize=8)
        page.insert_text((160, y), value, fontsize=8)
    return document


def make_notes_report(path, duplicate=False):
    make_report(path, historic=True)
    document = fitz.open(path)
    page = document[26]
    page.insert_text((400, 70), "Notes", fontsize=9)
    for number in range(1, 10):
        page.insert_text((400, 90 + number * 25), f"{number}. Source note {number}.", fontsize=9)
        if number == 1:
            page.insert_text((400, 105 + number * 25), "Continued on this line.", fontsize=9)
    if duplicate:
        page.insert_text((400, 350), "1. Duplicate note.", fontsize=9)
    output = path.with_name("notes.pdf")
    document.save(output)
    document.close()
    return output


class PropertyExtractionTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.path = Path(self.directory.name) / "report.pdf"
        self.addCleanup(self.directory.cleanup)

    def test_extracts_values_and_preserves_blank_cells(self):
        make_report(self.path)
        rows = extractor.extract(self.path, 2026, 11)
        self.assertEqual(len(rows), 18 * 26)
        self.assertEqual(rows[0]["values"], ["2", "$200,000", "$100,000", "$100,000", "4", "6", "98%", "25"])
        self.assertEqual(rows[25]["values"], ["0", None, None, None, "0", "3", None, None])

    def test_rejects_the_wrong_reporting_month(self):
        make_report(self.path)
        with self.assertRaisesRegex(ValueError, "requested reporting month"):
            extractor.extract(self.path, 2026, 10)

    def test_preserves_historic_sales_heading(self):
        make_report(self.path, historic_sales_label=True)
        rows = extractor.extract(self.path, 2026, 11)
        self.assertEqual(rows[0]["sales_label"], "Number of Sales")

    def test_extracts_historic_order_long_location_and_dom(self):
        make_report(self.path, historic=True)
        rows = extractor.extract(self.path, 2015, 11)
        self.assertEqual(rows[0]["location"], "Bradford West Gwillimbury")
        self.assertEqual(rows[0]["days_metric"], "average_dom")
        self.assertEqual(rows[4 * 26]["property_code"], "condo_townhouse")
        self.assertEqual(rows[10 * 26]["property_code"], "att_row_townhouse")
        self.assertEqual(rows[0]["values"][-1], "25")

    def test_extracts_25_page_historic_report_and_checks_report_month(self):
        make_report(self.path, historic=True)
        document = fitz.open(self.path)
        document.delete_pages(24, 25)
        shorter = self.path.with_name("shorter.pdf")
        document.save(shorter)
        document.close()

        rows = extractor.extract(shorter, 2015, 11)
        self.assertEqual(len(rows), 18 * 26)
        with self.assertRaisesRegex(ValueError, "requested reporting month"):
            extractor.extract(shorter, 2015, 10)

    def test_validates_legacy_report_using_multiple_dated_breakdown_pages(self):
        document = fitz.open()
        for index in range(10):
            page = document.new_page()
            if index == 0:
                page.insert_text((20, 40), "January, 2000")
            if index in (4, 5):
                page.insert_text((20, 40), f"Single-Family {'East' if index == 4 else 'West'} Breakdown January 2000")
        document.save(self.path)
        document.close()

        self.assertEqual(len(extractor.open_report(self.path, 2000, 1)), 10)
        with self.assertRaisesRegex(ValueError, "requested reporting month"):
            extractor.open_report(self.path, 2000, 2)
        with self.assertRaisesRegex(ValueError, "fewer than 24 pages"):
            extractor.extract(self.path, 2000, 1)

    def test_validates_legacy_report_with_a_front_notice(self):
        document = fitz.open()
        for index in range(10):
            page = document.new_page()
            if index == 0:
                page.insert_text((20, 40), "Changes to Market Watch")
            elif index == 1:
                page.insert_text((20, 40), "January 2000")
            elif index in (4, 5):
                page.insert_text((20, 40), f"Single-Family {'East' if index == 4 else 'West'} Breakdown January 2000")
        document.save(self.path)
        document.close()

        self.assertEqual(len(extractor.open_report(self.path, 2000, 1)), 10)
        with self.assertRaisesRegex(ValueError, "requested reporting month"):
            extractor.open_report(self.path, 2000, 2)

    def test_extracts_historic_plural_titles_and_nonbreaking_spaces(self):
        make_report(self.path, historic=True, historic_title_variants=True)
        rows = extractor.extract(self.path, 2015, 11)
        self.assertEqual(len(rows), 18 * 26)
        self.assertEqual(rows[6 * 26]["property_code"], "condo_apartment")

    def test_normalizes_historic_unicode_dash_cells(self):
        page = Mock()
        page.rect.height = 1000
        page.get_text.return_value = [(20, 20, 25, 30, "‐", 0, 0, 0)]
        self.assertEqual(extractor.words_by_row(page)[0][0][4], "-")

    def test_rejects_an_unrecognized_header(self):
        make_report(self.path, wrong_header=True)
        with self.assertRaisesRegex(ValueError, "Active column"):
            extractor.extract(self.path, 2026, 11)

    def test_does_not_confuse_semi_detached_with_detached(self):
        make_report(self.path, wrong_title=True)
        with self.assertRaisesRegex(ValueError, "unexpected property title"):
            extractor.extract(self.path, 2026, 11)

    def test_rejects_inconsistent_price_arithmetic(self):
        make_report(self.path, wrong_average=True)
        with self.assertRaisesRegex(ValueError, "inconsistent average price"):
            extractor.extract(self.path, 2026, 11)

    def test_extracts_all_home_monthly_and_year_to_date_tables(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_all_home_tables

        make_report(self.path, all_home=True)
        pages = extract_trreb_all_home_tables.extract_tables(self.path, 2026, 11)
        self.assertEqual([len(page["rows"]) for page in pages], [26, 26, 26, 26])
        self.assertEqual(pages[0]["metrics"][5:8],
                         ["sales_to_new_listings_trend", "active_listings", "months_of_inventory_trend"])
        self.assertEqual(pages[0]["rows"][0]["values"][-3:], ["98%", "25", "35"])
        self.assertEqual(pages[2]["period_type"], "year_to_date")
        self.assertEqual(pages[2]["metrics"][-2:], ["average_ldom", "average_pdom"])

    def test_extracts_2011_short_all_home_tables_and_rejects_partial_trend_headers(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_all_home_tables

        pages = []
        monthly_labels = ["Number of Sales", "Dollar Volume1", "Average Price1", "Median Price1",
                          "New Listings2", "Active Listings3", "Avg. SP/LP4", "Avg. DOM5"]
        for index in range(4):
            monthly = index < 2
            labels = monthly_labels if monthly else monthly_labels[:5] + monthly_labels[6:]
            period = "OCTOBER" if monthly else "YEAR‐TO‐DATE"
            page = Mock()
            page.rect.width = 1000
            page.get_text.return_value = "\n".join(
                [f"ALL\u00a0HOME\u00a0TYPES,\u00a0{period}\u00a02011", "ALL AREAS"] + labels
            )
            values = ["2", "$200,000", "$100,000", "$100,000", "4"]
            if monthly:
                values.append("6")
            values += ["98%", "25"]
            page.words = [(20, 100, 40, 110, "Area")] + [
                (80 + i * 80, 100, 100 + i * 80, 110, value) for i, value in enumerate(values)
            ]
            pages.append(page)
        expected = [{"page": page, "location": "Area"} for page in (7, 8)]
        with patch.object(extract_trreb_all_home_tables, "open_report", return_value=[None, None] + pages), \
             patch.object(extract_trreb_all_home_tables, "extract", return_value=expected), \
             patch.object(extract_trreb_all_home_tables, "words_by_row", side_effect=lambda page: [page.words]):
            result = extract_trreb_all_home_tables.extract_tables(self.path, 2011, 10)
            self.assertEqual(result[0]["metric_labels"], monthly_labels)
            self.assertNotIn("sales_to_new_listings_trend", result[0]["metrics"])
            self.assertEqual(result[0]["rows"][0]["values"][-2:], ["98%", "25"])
            pages[0].get_text.return_value += "\nSNLR"
            with self.assertRaisesRegex(ValueError, "incomplete trend"):
                extract_trreb_all_home_tables.extract_tables(self.path, 2011, 10)

    def test_extracts_hpi_values_and_keeps_omitted_cells(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_hpi_tables

        make_report(self.path, historic=True, all_home=True)
        document = fitz.open(self.path)
        for page_number in (24, 25):
            page = document[page_number]
            page.insert_text((20, 40), "Home Price Index Composite Detached Attached Townhouse Apartment Benchmark November 2015")
            for number in range(26):
                y = 110 + number * 25
                label = "Bradford West Gwillimbury" if number == 0 else f"Location {chr(65 + number)}"
                page.insert_text((20, y), label, fontsize=8)
                values = ["166.2", "$490,100", "8.91%"] * 5
                if number == 1:
                    values[9:12] = [None, None, "-100.00%"]
                for index, value in enumerate(values):
                    if value is not None:
                        insert_right(page, 215 + 55 * index, y, value)
        output = self.path.with_name("hpi.pdf")
        document.save(output)
        document.close()

        pages = extract_trreb_hpi_tables.extract_tables(output, 2015, 11)
        self.assertEqual(pages[0]["rows"][0]["values"], ["166.2", "$490,100", "8.91%"])
        self.assertEqual(pages[0]["rows"][8]["values"], [None, None, "-100.00%"])

    def test_extracts_price_ranges_and_preserves_blank_cells_and_source_discrepancies(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_price_ranges

        report = make_price_report(self.path, incorrect_summary=True)
        pages = extract_trreb_price_ranges.extract_tables(report, 2015, 11)
        self.assertEqual([page["period_type"] for page in pages], ["monthly", "year_to_date"])
        self.assertEqual(pages[0]["rows"][1]["values"][8:10], [None, "5"])
        self.assertEqual(pages[0]["rows"][1]["lower"], 100000)
        self.assertIsNone(pages[0]["rows"][1]["upper"])
        self.assertIn("detached: price ranges sum to 3 but summary reports 4", pages[0]["warnings"])

    def test_rejects_price_range_row_with_inconsistent_total(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_price_ranges

        report = make_price_report(self.path, incorrect_row_total=True)
        with self.assertRaisesRegex(ValueError, "sales do not add up"):
            extract_trreb_price_ranges.extract_tables(report, 2015, 11)

    def test_extracts_historical_revisions_and_future_blanks(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_historical_tables

        report = make_history_report(self.path)
        result = extract_trreb_historical_tables.extract_tables(report, 2015, 11)
        self.assertEqual(result["annual"][0]["year"], 2009)
        self.assertEqual(result["monthly"][0]["values"], ["1,000", "$500,000"])
        self.assertEqual(result["monthly"][-2]["values"], ["-", "-"])
        self.assertEqual(result["monthly"][-1]["period_type"], "year_to_date")

    def test_rejects_overlapping_historical_values(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_historical_tables

        report = make_history_report(self.path, duplicate_summary=True)
        with self.assertRaisesRegex(ValueError, "ambiguous value"):
            extract_trreb_historical_tables.extract_tables(report, 2015, 11)

    def test_extracts_short_historical_report_with_only_current_year_months(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_historical_tables

        document = fitz.open()
        page = document.new_page(width=1000, height=1000)
        page.insert_text((20, 40), "Historic Annual Statistics", fontsize=9)
        for index, row_year in enumerate(range(2006, 2011)):
            y = 80 + index * 20
            page.insert_text((20, y), str(row_year), fontsize=9)
            insert_right(page, 140, y, "1,000")
            insert_right(page, 220, y, "$500,000")
        page.insert_text((20, 200), "2011", fontsize=9)
        page.insert_text((60, 196.5), "STATISTICS1,7", fontsize=9)
        for index, name in enumerate(("January", "February", "March", "April", "May", "June", "July",
                                      "August", "September", "October", "November", "December")):
            y = 230 + index * 20
            page.insert_text((20, y), name, fontsize=9)
            insert_right(page, 140, y, "1,000" if index < 7 else "-")
            insert_right(page, 220, y, "$500,000" if index < 7 else "-")
        page.insert_text((20, 490), "Year-to-Date", fontsize=9)
        insert_right(page, 140, 490, "7,000")
        insert_right(page, 220, 490, "$500,000")
        self.addCleanup(document.close)

        with patch.object(extract_trreb_historical_tables, "open_report", return_value=[None] * 24 + [page]):
            result = extract_trreb_historical_tables.extract_tables(self.path, 2011, 7)

        self.assertEqual(result["page"], 25)
        self.assertEqual(len(result["annual"]), 5)
        self.assertEqual(len(result["monthly"]), 13)
        self.assertEqual(result["monthly"][-1]["values"], ["7,000", "$500,000"])
        self.assertEqual(result["monthly"][7]["values"], ["-", "-"])

    def test_extracts_indicator_observation_periods_and_mortgage_terms(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_economic_indicators

        report = make_economic_report(self.path)
        observations = extract_trreb_economic_indicators.extract_tables(report, 2026, 11)["observations"]
        self.assertEqual((observations[0]["year"], observations[0]["month"], observations[0]["period_type"]),
                         (2026, 4, "quarterly"))
        self.assertEqual(observations[2]["seasonal_adjustment"], "seasonally_adjusted")
        self.assertEqual((observations[-1]["month"], observations[-1]["term_months"], observations[-1]["value"]),
                         (10, 60, "6.19%"))

    def test_rejects_mortgage_rates_without_a_reference_period(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_economic_indicators

        report = make_economic_report(self.path, mortgage_date="")
        with self.assertRaisesRegex(ValueError, "missing rate reference month"):
            extract_trreb_economic_indicators.extract_tables(report, 2026, 11)

    def test_extracts_indicator_year_from_a_slightly_offset_text_row(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_economic_indicators

        report = make_economic_report(self.path, split_inflation_year=True, inflation_year="2020")
        result = extract_trreb_economic_indicators.extract_tables(report, 2026, 11)

        self.assertEqual((result["observations"][3]["year"], result["observations"][3]["month"]), (2020, 9))
        self.assertIn("inflation: source reference period is more than 12 months before the report month",
                      result["warnings"])

    def test_flags_source_indicator_reference_period_after_report_month(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_economic_indicators

        report = make_economic_report(self.path, mortgage_date="December 2026")
        result = extract_trreb_economic_indicators.extract_tables(report, 2026, 11)
        self.assertEqual(result["observations"][-1]["month"], 12)
        self.assertEqual(len(result["warnings"]), 3)

    def test_extracts_legacy_indicator_dates_and_parenthesized_negative_values(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_economic_indicators

        document = make_legacy_economic_page()
        self.addCleanup(document.close)
        result = extract_trreb_economic_indicators.extract_legacy_tables(document[0], 2017, 1)

        self.assertEqual((result["observations"][0]["year"], result["observations"][0]["month"]), (2016, 7))
        self.assertEqual(result["observations"][1]["value"], "-0.4%")
        self.assertEqual(result["observations"][1]["source_value"], "(0.4%)")
        self.assertEqual((result["observations"][-1]["term_months"], result["observations"][-1]["value"]), (60, "4.64%"))

    def test_rejects_conflicting_legacy_indicator_values(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_economic_indicators

        document = make_legacy_economic_page(ambiguous_value=True)
        self.addCleanup(document.close)
        with self.assertRaisesRegex(ValueError, "ambiguous observation"):
            extract_trreb_economic_indicators.extract_legacy_tables(document[0], 2017, 1)

    def test_extracts_abbreviated_legacy_mortgage_reference_month(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_economic_indicators

        document = make_legacy_economic_page(mortgage_heading="Mortgage Rates (Jan. 2015)iv")
        self.addCleanup(document.close)
        result = extract_trreb_economic_indicators.extract_legacy_tables(document[0], 2017, 1)

        self.assertEqual((result["observations"][-1]["year"], result["observations"][-1]["month"]), (2015, 1))

    def test_extracts_joined_legacy_dates_and_sept_mortgage_reference(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_economic_indicators

        document = make_legacy_economic_page(
            joined_observation_date=True, mortgage_heading="Mortgage Rates (Sept. 2016)iv"
        )
        self.addCleanup(document.close)
        with patch.object(extract_trreb_economic_indicators, "open_report", return_value=document):
            result = extract_trreb_economic_indicators.extract_tables(self.path, 2014, 9)

        self.assertEqual((result["observations"][1]["year"], result["observations"][1]["month"]), (2016, 12))
        self.assertEqual((result["observations"][-1]["year"], result["observations"][-1]["month"]), (2016, 9))
        self.assertIn("employment: source reference period is after the report month", result["warnings"])

    def test_extracts_numbered_report_notes_and_continuation_lines(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_report_notes

        report = make_notes_report(self.path)
        notes = extract_trreb_report_notes.extract_notes(report, 2015, 11)["notes"]
        self.assertEqual(len(notes), 9)
        self.assertEqual(notes[0]["text"], "1. Source note 1.\nContinued on this line.")

    def test_extracts_seven_notes_from_2011_short_report(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_report_notes

        document = fitz.open()
        for _ in range(25):
            page = document.new_page(width=1000, height=1000)
        page.insert_text((400, 70), "Notes", fontsize=9)
        for number in range(1, 8):
            page.insert_text((400, 90 + number * 25), f"{number}. Source note.", fontsize=9)
        self.addCleanup(document.close)

        with patch.object(extract_trreb_report_notes, "open_report", return_value=document):
            result = extract_trreb_report_notes.extract_notes(self.path, 2011, 7)
            self.assertEqual(result["page"], 25)
            self.assertEqual([note["number"] for note in result["notes"]], list(range(1, 8)))
            with self.assertRaisesRegex(ValueError, "incomplete or duplicate"):
                extract_trreb_report_notes.extract_notes(self.path, 2011, 11)

    def test_rejects_duplicate_report_notes(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts"))
        import extract_trreb_report_notes

        report = make_notes_report(self.path, duplicate=True)
        with self.assertRaisesRegex(ValueError, "duplicate report notes"):
            extract_trreb_report_notes.extract_notes(report, 2015, 11)


if __name__ == "__main__":
    unittest.main()
