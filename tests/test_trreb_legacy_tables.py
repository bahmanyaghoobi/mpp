import sys
import tempfile
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

import fitz


ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "scripts"))
import extract_trreb_legacy_tables as extractor
import extract_trreb_legacy_properties as properties


def insert_right(page, right, y, text):
    page.insert_text((right - fitz.get_text_length(text, fontsize=9), y), text, fontsize=9)


def make_report(path, modern_columns=False, bad_average=False, missing_cell=False, duplicate_cell=False):
    document = fitz.open()
    year = 2005 if modern_columns else 2000
    for index in range(10):
        page = document.new_page(width=1000, height=1000)
        if index == 0:
            page.insert_text((20, 40), f"January {year}")
        if index in (4, 5):
            page.insert_text((20, 40), f"Single-Family {'East' if index == 4 else 'West'} Breakdown January {year}")
        if index not in (2, 3):
            continue
        headings = (["Area", "Active", "New", "Sales", "Volume", "Avg", "Med", "DOM", "%List"]
                    if modern_columns else ["Area", "Listed", "Re-runs", "Sales", "Volume", "Av.", "Med."])
        for column, heading in enumerate(headings):
            page.insert_text((20 + column * 95, 80), heading, fontsize=9)
        regions = ("E", "W") if index == 2 else ("C", "N")
        for region_index, region in enumerate(regions):
            for number in range(1, 11):
                y = 110 + (region_index * 10 + number) * 25
                page.insert_text((20, y), f"{region}{number:02d}", fontsize=9)
                values = (["6", "4", "2", "$200,000", "$100,000", "$100,000", "25", "98"]
                          if modern_columns else ["4", "1", "2", "$200,000", "$100,000", "$100,000"])
                if bad_average and index == 2 and region_index == 0 and number == 1:
                    values[4] = "$90,000"
                if missing_cell and index == 2 and region_index == 0 and number == 1:
                    values.pop()
                for column, value in enumerate(values):
                    insert_right(page, 20 + (column + 1) * 95 + 60, y, value)
                if duplicate_cell and index == 2 and region_index == 0 and number == 1:
                    insert_right(page, 20 + len(values) * 95 + 60, y, values[-1])
    document.save(path)
    document.close()


class LegacyDistrictExtractionTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.path = Path(self.directory.name) / "report.pdf"
        self.addCleanup(self.directory.cleanup)

    def test_extracts_the_published_old_and_new_monthly_columns(self):
        for modern in (False, True):
            with self.subTest(modern=modern):
                path = self.path.with_name(f"{modern}.pdf")
                make_report(path, modern_columns=modern)
                result = extractor.extract_tables(path, 2005 if modern else 2000, 1)
                self.assertEqual(sum(len(table["rows"]) for table in result["tables"]), 40)
                self.assertEqual(result["tables"][0]["rows"][0]["location"], "E01")
                self.assertEqual(result["tables"][0]["metrics"][:2],
                                 ["active_listings", "new_listings"] if modern else ["listed", "reruns"])
                self.assertEqual(result["tables"][0]["rows"][0]["values"][3], "$200,000")

    def test_preserves_published_blank_cells_as_unavailable(self):
        make_report(self.path, missing_cell=True)
        result = extractor.extract_tables(self.path, 2000, 1)
        self.assertIsNone(result["tables"][0]["rows"][0]["values"][-1])

    def test_rejects_inconsistent_average_and_overlapping_cells(self):
        for name, options, error in (
            ("average", {"bad_average": True}, "inconsistent average price"),
            ("duplicate", {"duplicate_cell": True}, "incomplete or ambiguous"),
        ):
            with self.subTest(name=name):
                path = self.path.with_name(f"{name}.pdf")
                make_report(path, **options)
                with self.assertRaisesRegex(ValueError, error):
                    extractor.extract_tables(path, 2000, 1)


class LegacyPropertySalesValidationTest(unittest.TestCase):
    def test_derives_separate_district_estimates_without_changing_published_values(self):
        tables = [
            {"metrics": ["sales", "average_price"], "rows": [
                {"location": "E01", "values": ["3", "100"]},
                {"location": "E02", "values": ["-", "-"]},
            ]},
            {"metrics": ["sales", "average_price"], "rows": [
                {"location": "E01", "values": ["2", "200"]},
                {"location": "E02", "values": ["-", "-"]},
            ]},
        ]
        districts = [{"page": 3, "metrics": ["sales", "dollar_volume", "average_price"], "rows": [
            {"location": "E01", "values": ["6", "800", "133"]},
            {"location": "E02", "values": ["-", "-", "-"]},
        ]}]
        estimates = properties.property_derived_district_totals(tables, districts)
        self.assertEqual([(item["metric"], item["value"], item["published_value"]) for item in estimates], [
            ("sales", "5", "6"), ("dollar_volume", "700", "800"), ("average_price", "140", "133"),
        ])
        self.assertEqual(districts[0]["rows"][0]["values"], ["6", "800", "133"])
        tables[0]["rows"][0]["values"][0] = None
        with self.assertRaisesRegex(ValueError, "Unextractable property sales"):
            properties.property_derived_district_totals(tables, districts)

    def test_missing_property_row_is_estimated_with_unavailable_unrecoverable_cells(self):
        metrics = ["active_listings", "sales", "average_price", "median_price",
                   "legacy_sales_to_active_ratio", "average_sale_to_list_ratio"]
        tables = [{"property_code": "detached", "property_label": "Detached", "metrics": metrics,
                   "rows": [{"location": "W28", "values": ["1", "1", "100", "100", "100", "100"]}]}]
        for code, _ in properties.PROPERTY_NAMES:
            if code != "detached":
                tables.append({"property_code": code, "metrics": metrics, "rows": [
                    {"location": "W29", "values": ["1", "1", "100", "100", "100", "100"]}
                ]})
        districts = [{"page": 7, "metrics": ["active_listings", "sales", "dollar_volume"], "rows": [
            {"location": "W29", "values": ["17", "12", "1700"]},
        ]}]
        unavailable = properties.estimate_missing_property_row(tables, districts, "W29", "detached")
        row = tables[0]["rows"][-1]
        self.assertTrue(row["synthetic_row"])
        self.assertEqual(row["values"], ["10", "5", "200", None, "50.0", None])
        self.assertEqual([item["metric"] for item in unavailable], ["median_price", "average_sale_to_list_ratio"])
        self.assertEqual(row["source_page"], 7)
        with self.assertRaisesRegex(ValueError, "Cannot estimate property row"):
            properties.estimate_missing_property_row(tables, districts, "W29", "detached")

    def test_infers_only_an_unambiguous_blank_district_label_between_published_neighbors(self):
        table = {"rows": [
            {"location": "N-8", "values": ["-", "-", "-"]},
            {"location": "N-9", "values": ["-", "-", "-"]},
            {"location": "N-11", "values": ["-", "-", "-"]},
        ]}
        districts = [{"rows": [{"location": label} for label in ("N-8", "N-10", "N-11")]}]
        properties.infer_placeholder_district_labels([table], districts)
        row = table["rows"][1]
        self.assertEqual(row["location"], "N-9")
        self.assertEqual(row["inferred_location"], "N-10")
        self.assertEqual(row["location_estimate"]["source_label"], "N-9")

        row.pop("inferred_location")
        row.pop("location_estimate")
        row["values"][0] = "1"
        properties.infer_placeholder_district_labels([table], districts)
        self.assertNotIn("inferred_location", row)

    def test_infers_swapped_districts_only_when_both_totals_and_volumes_support_them(self):
        table = {"metrics": ["sales", "average_price", "median_price"], "rows": [
            {"location": "N06", "values": ["1", "173,000", "173,000"]},
            {"location": "N07", "values": ["-", "-", "-"]},
        ]}
        districts = [{"metrics": ["sales", "dollar_volume"], "rows": [
            {"location": "N06", "values": ["0", "0"]},
            {"location": "N07", "values": ["1", "173,000"]},
        ]}]
        properties.infer_swapped_districts([table], districts)
        first, second = table["rows"]
        self.assertEqual((first["location"], first["inferred_location"]), ("N06", "N07"))
        self.assertEqual((second["location"], second["inferred_location"]), ("N07", "N06"))
        self.assertEqual(first["location_estimate"]["source_label"], "N06")
        self.assertEqual(first["values"], ["1", "173,000", "173,000"])
        properties.validate_sales_totals([table], districts)
        properties.validate_sales_volumes([table], districts)

        del first["inferred_location"], first["location_estimate"]
        del second["inferred_location"], second["location_estimate"]
        districts[0]["rows"][1]["values"][1] = "170,000"
        properties.infer_swapped_districts([table], districts)
        self.assertNotIn("inferred_location", first)

    def test_does_not_infer_when_multiple_row_swaps_fit_the_district_totals(self):
        tables = [
            {"metrics": ["sales", "average_price"], "rows": [
                {"location": "N06", "values": ["1", "100"]},
                {"location": "N07", "values": ["-", "-"]},
            ]}
            for _ in range(2)
        ]
        districts = [{"metrics": ["sales", "dollar_volume"], "rows": [
            {"location": "N06", "values": ["1", "100"]},
            {"location": "N07", "values": ["1", "100"]},
        ]}]
        properties.infer_swapped_districts(tables, districts)
        self.assertTrue(all("inferred_location" not in row for table in tables for row in table["rows"]))

    def test_accepts_matching_totals_and_an_unavailable_district_total(self):
        property_tables = [
            {"metrics": ["sales"], "rows": [
                {"location": "E01", "values": ["3"]},
                {"location": "E02", "values": ["-"]},
                {"location": "E03", "values": ["2"]},
            ]},
            {"metrics": ["sales"], "rows": [
                {"location": "E01", "values": ["2"]},
                {"location": "E02", "values": ["-"]},
                {"location": "E03", "values": ["-"]},
            ]},
        ]
        district_tables = [{"metrics": ["sales"], "rows": [
            {"location": "E01", "values": ["5"]},
            {"location": "E03", "values": ["N/A"]},
        ]}]
        properties.validate_sales_totals(property_tables, district_tables)

    def test_rejects_mismatched_or_missing_districts_and_fractional_counts(self):
        for rows, expected in (
            ([{"location": "E01", "values": ["4"]}], "do not match"),
            ([{"location": "E02", "values": ["1"]}], "omit districts"),
            ([{"location": "E01", "values": ["5"]}, {"location": "E02", "values": ["1"]}],
             "missing district E02"),
            ([{"location": "E01", "values": ["5.5"]}], "Invalid property sales count"),
        ):
            with self.subTest(rows=rows):
                with self.assertRaisesRegex(ValueError, expected):
                    properties.validate_sales_totals(
                        [{"metrics": ["sales"], "rows": rows}],
                        [{"metrics": ["sales"], "rows": [{"location": "E01", "values": ["5"]}]}],
                    )

    def test_checks_sales_weighted_prices_against_district_volume(self):
        property_tables = [
            {"metrics": ["sales", "average_price"], "rows": [
                {"location": "E01", "values": ["3", "100,000"]},
            ]},
            {"metrics": ["sales", "average_price"], "rows": [
                {"location": "E01", "values": ["2", "200,000"]},
            ]},
        ]
        district_tables = [{"metrics": ["dollar_volume"], "rows": [
            {"location": "E01", "values": ["700,000"]},
        ]}]
        properties.validate_sales_volumes(property_tables, district_tables)

        property_tables[1]["rows"][0]["values"][1] = "201,000"
        with self.assertRaisesRegex(ValueError, "do not match district volume"):
            properties.validate_sales_volumes(property_tables, district_tables)

        property_tables[1]["rows"][0]["values"][1] = "-"
        with self.assertRaisesRegex(ValueError, "Missing average price"):
            properties.validate_sales_volumes(property_tables, district_tables)

    def test_estimates_sales_only_when_district_total_and_volume_identify_one_digit_error(self):
        tables = [
            {"metrics": ["sales", "average_price"], "rows": [
                {"location": "E01", "values": ["18", "100"]},
            ]},
            {"metrics": ["sales", "average_price"], "rows": [
                {"location": "E01", "values": ["2", "200"]},
            ]},
        ]
        districts = [{"metrics": ["sales", "dollar_volume"], "rows": [
            {"location": "E01", "values": ["120", "12200"]},
        ]}]
        with self.assertRaisesRegex(ValueError, "do not match"):
            properties.validate_sales_totals(tables, districts)

        properties.validate_sales_totals(tables, districts, allow_estimates=True)
        row = tables[0]["rows"][0]
        self.assertEqual(row["values"][0], "118")
        self.assertEqual(row["estimated_cells"][0]["source_text"], "18")
        properties.validate_sales_volumes(tables, districts)

        row["values"][0] = "18"
        tables[1]["rows"][0]["values"] = ["28", "100"]
        districts[0]["rows"][0]["values"] = ["146", "14600"]
        with self.assertRaisesRegex(ValueError, "do not match"):
            properties.validate_sales_totals(tables, districts, allow_estimates=True)

    def test_estimates_unavailable_sales_only_from_unique_district_total_and_volume(self):
        tables = [
            {"metrics": ["sales", "average_price"], "rows": [
                {"location": "W18", "values": ["14", "100"]},
            ]},
            {"metrics": ["sales", "average_price"], "rows": [
                {"location": "W18", "values": ["-", "200"]},
            ]},
        ]
        districts = [{"metrics": ["sales", "dollar_volume"], "rows": [
            {"location": "W18", "values": ["23", "3200"]},
        ]}]
        with self.assertRaisesRegex(ValueError, "do not match"):
            properties.validate_sales_totals(tables, districts)
        properties.validate_sales_totals(tables, districts, allow_estimates=True)
        row = tables[1]["rows"][0]
        self.assertEqual(row["values"][0], "9")
        self.assertEqual(row["estimated_cells"][0]["source_text"], "-")
        properties.validate_sales_volumes(tables, districts)

        row["values"][0] = "-"
        districts[0]["rows"][0]["values"][1] = "3300"
        with self.assertRaisesRegex(ValueError, "do not match"):
            properties.validate_sales_totals(tables, districts, allow_estimates=True)

    def test_estimates_one_sale_and_small_average_change_when_district_volume_supports_it(self):
        tables = [
            {"metrics": ["sales", "average_price"], "rows": [
                {"location": "N19", "values": [count, price]},
            ]}
            for count, price in (
                ("24", "$235,767"), ("1", "$145,000"), ("1", "$120,000"),
                ("3", "$167,000"), ("1", "$135,000"), ("5", "$154,100"),
            )
        ]
        districts = [{"metrics": ["sales", "dollar_volume"], "rows": [
            {"location": "N19", "values": ["36", "$7,564,900"]},
        ]}]
        with self.assertRaisesRegex(ValueError, "do not match"):
            properties.validate_sales_totals(tables, districts)

        properties.validate_sales_totals(tables, districts, allow_estimates=True)
        row = tables[0]["rows"][0]
        self.assertEqual(row["values"], ["25", "235736"])
        self.assertEqual([cell["source_text"] for cell in row["estimated_cells"]], ["24", "$235,767"])
        properties.validate_sales_volumes(tables, districts)

        row["values"] = ["24", "$235,767"]
        row.pop("estimated_cells")
        districts[0]["rows"][0]["values"][1] = "$7,560,000"
        with self.assertRaisesRegex(ValueError, "do not match"):
            properties.validate_sales_totals(tables, districts, allow_estimates=True)

    def test_rejects_property_ratio_conflicting_with_counts(self):
        table = {"metrics": ["active_listings", "sales", "legacy_sales_to_active_ratio"], "rows": [
            {"location": "E01", "values": ["103", "19", "18.5"]},
        ]}
        properties.validate_sales_ratios([table])

        table["rows"][0]["values"][2] = "19.5"
        with self.assertRaisesRegex(ValueError, "ratio conflicts"):
            properties.validate_sales_ratios([table])

    def test_estimates_an_omitted_active_digit_only_with_opt_in_and_unique_ratio(self):
        table = {"metrics": ["active_listings", "sales", "legacy_sales_to_active_ratio"], "rows": [
            {"location": "W03", "values": ["11", "36", "32.4"]},
        ]}
        with self.assertRaisesRegex(ValueError, "ratio conflicts"):
            properties.validate_sales_ratios([table])

        properties.validate_sales_ratios([table], allow_estimates=True)
        row = table["rows"][0]
        self.assertEqual(row["values"][0], "111")
        self.assertEqual(row["estimated_cells"][0]["source_text"], "11")
        self.assertEqual(row["estimated_cells"][0]["metric"], "active_listings")

        row["values"] = ["136", "44", "33.9"]
        with self.assertRaisesRegex(ValueError, "ratio conflicts"):
            properties.validate_sales_ratios([table], allow_estimates=True)

    def test_estimates_ratio_only_when_both_district_counts_corroborate_property_counts(self):
        table = {"metrics": ["active_listings", "sales", "legacy_sales_to_active_ratio"], "rows": [
            {"location": "W24", "values": ["30", "20", "69.0"]},
        ]}
        districts = [{"metrics": ["active_listings", "sales"], "rows": [
            {"location": "W24", "values": ["30", "20"]},
        ]}]
        with self.assertRaisesRegex(ValueError, "ratio conflicts"):
            properties.validate_sales_ratios([table], district_tables=districts)

        properties.validate_sales_ratios([table], allow_estimates=True, district_tables=districts)
        row = table["rows"][0]
        self.assertEqual(row["values"][2], "66.7")
        self.assertEqual(row["estimated_cells"][0]["source_text"], "69.0")
        self.assertEqual(row["estimated_cells"][0]["metric"], "legacy_sales_to_active_ratio")

        row["values"][2] = "69.0"
        for values in (["29", "20"], ["30", "21"]):
            districts[0]["rows"][0]["values"] = values
            with self.assertRaisesRegex(ValueError, "ratio conflicts"):
                properties.validate_sales_ratios([table], allow_estimates=True, district_tables=districts)

    def test_requires_district_active_total_for_shifted_count_estimates(self):
        table = {"metrics": ["active_listings", "sales", "legacy_sales_to_active_ratio"], "rows": [{
            "location": "E09", "values": ["1", "-", "-"],
            "estimated_cells": [{"metric": "active_listings", "requires_district_active_total": True}],
        }]}
        districts = [{"metrics": ["active_listings", "sales"], "rows": [
            {"location": "E09", "values": ["1", "-"]},
        ]}]
        properties.validate_sales_ratios([table], allow_estimates=True, district_tables=districts)
        districts[0]["rows"][0]["values"][0] = "2"
        with self.assertRaisesRegex(ValueError, "do not match district total"):
            properties.validate_sales_ratios([table], allow_estimates=True, district_tables=districts)

    def test_estimates_one_blank_active_count_from_district_total_and_ratio(self):
        table = {"metrics": ["active_listings", "sales", "legacy_sales_to_active_ratio"], "rows": [{
            "location": "W29", "values": [None, "3", "50.0"],
        }]}
        other = {"metrics": table["metrics"], "rows": [{
            "location": "W29", "values": ["94", "28", "29.8"],
        }]}
        districts = [{"metrics": ["active_listings", "sales"], "rows": [
            {"location": "W29", "values": ["100", "31"]},
        ]}]
        with self.assertRaisesRegex(ValueError, "ratio conflicts"):
            properties.validate_sales_ratios([table, other], district_tables=districts)
        properties.validate_sales_ratios([table, other], allow_estimates=True, district_tables=districts)
        row = table["rows"][0]
        self.assertEqual(row["values"][0], "6")
        self.assertEqual(row["estimated_cells"][0]["source_text"], "(blank)")

        row["values"][0] = None
        districts[0]["rows"][0]["values"][0] = "99"
        with self.assertRaisesRegex(ValueError, "ratio conflicts"):
            properties.validate_sales_ratios([table, other], allow_estimates=True, district_tables=districts)


class LegacyPropertyExtractionTest(unittest.TestCase):
    def test_recognizes_singular_published_heading_and_sales_label(self):
        title = [(0, 0, 0, 0, "Townhouse"), (0, 0, 0, 0, "Condominium")]
        self.assertEqual(properties.headings(title)[0][0], "condo_townhouse")
        header = [(i * 20, 0, i * 20 + 10, 10, text) for i, text in enumerate(
            ("Sale", "Av.", "Price", "Med.", "Price")
        )]
        groups = properties.column_groups(header, 1)
        self.assertEqual(groups[0]["metrics"], ["sales", "average_price", "median_price"])
        self.assertEqual(groups[0]["labels"][0], "Sale")

    def test_records_a_completely_blank_property_row_as_unavailable(self):
        page = SimpleNamespace(rect=fitz.Rect(0, 0, 612, 792))
        label = (318, 100, 338, 110, "E21")
        groups = [{"label_anchor": 318, "anchors": [358, 392, 452, 507, 541, 575]}]
        self.assertEqual(
            properties.six_column_values(page, [label], label, groups, 0, 3),
            ([None] * 6, None),
        )
        unknown = (350, 100, 358, 110, "?")
        with self.assertRaisesRegex(ValueError, "unrecognized text"):
            properties.six_column_values(page, [label, unknown], label, groups, 0, 3)

    def test_estimates_blank_median_only_for_a_single_sale(self):
        label = (40, 100, 50, 110, "C-15")
        groups = [{"anchors": [100, 200, 300]}]
        values = ["1", "310,000", None]
        estimated = properties.estimate_single_sale_median(values, [label], label, groups, 0, 3)
        self.assertEqual(values[2], "310,000")
        self.assertEqual(estimated["source_text"], "(blank)")

        self.assertIsNone(properties.estimate_single_sale_median(
            ["2", "310,000", None], [label], label, groups, 0, 3
        ))
        unknown = (290, 100, 300, 110, "?")
        with self.assertRaisesRegex(ValueError, "unrecognized text"):
            properties.estimate_single_sale_median(
                ["1", "310,000", None], [label, unknown], label, groups, 0, 3
            )

    def test_only_deduplicates_repeated_rows_with_no_values(self):
        label = (40, 100, 60, 110, "C-15")
        words = [label] + [(right - 3, 100, right, 110, "-") for right in (100, 200, 300)]
        previous = {"location": "C-15", "values": ["-", "-", "-"]}
        self.assertTrue(properties.is_redundant_unavailable_row(previous, label, words, 3))
        words[-1] = (297, 100, 300, 110, "123")
        self.assertFalse(properties.is_redundant_unavailable_row(previous, label, words, 3))
        previous["values"][0] = "1"
        self.assertFalse(properties.is_redundant_unavailable_row(previous, label, words, 3))

    def test_reassembles_district_label_only_when_glyphs_share_a_span(self):
        label = (318, 100, 333, 110, "W2", 1, 2, 0)
        suffix = (334, 100, 342, 110, "3\u2002", 1, 2, 1)
        span = {
            "bbox": (318, 100, 342, 110),
            "chars": [{"c": char} for char in "W2\t3\u2002"],
        }
        page = SimpleNamespace(get_text=lambda kind: {
            "blocks": [{"lines": [{"spans": [span]}]}],
        })

        result = properties.join_split_district_label(page, label, [label, suffix])

        self.assertEqual(result[4], "W23")
        self.assertEqual(result[2], suffix[2])
        span["chars"] = [{"c": char} for char in "W2 3 "]
        self.assertEqual(properties.join_split_district_label(page, label, [label, suffix])[4], "W23")
        span["chars"] = [{"c": char} for char in "W2\t4"]
        self.assertEqual(properties.join_split_district_label(page, label, [label, suffix]), label)
        self.assertEqual(properties.join_split_district_label(page, label, [label]), label)

    def test_extracts_touching_price_and_ratio_as_separate_six_column_cells(self):
        document = fitz.open()
        page = document.new_page(width=792, height=612)
        page.insert_text((40, 100), "E17", fontsize=9)
        for right, text in ((100, "2"), (130, "3"), (200, "$166,667"), (340, "97")):
            insert_right(page, right, 100, text)
        price = "$143,000"
        ratio = "150.0"
        start = 260 - fitz.get_text_length(price, fontsize=9)
        page.insert_text((start, 100), price + ratio, fontsize=9)
        self.addCleanup(document.close)
        words = page.get_text("words")
        label = next(word for word in words if word[4] == "E17")
        groups = [{
            "label_anchor": 40,
            "anchors": [100, 130, 200, 260, 260 + fitz.get_text_length(ratio, fontsize=9), 340],
        }]

        values, estimated = properties.six_column_values(page, words, label, groups, 0, 3)

        self.assertEqual(values, ["2", "3", "$166,667", "$143,000", "150.0", "97"])
        self.assertIsNone(estimated)
        self.assertEqual(
            properties.six_column_values(
                page, [word for word in words if word[4] != "$166,667"], label, groups, 0, 3
            ),
            (["2", "3", None, "$143,000", "150.0", "97"], None),
        )
        self.assertEqual(
            properties.six_column_values(
                page, [word for word in words if word[4] not in ("$166,667", "97")], label, groups, 0, 3
            ),
            (["2", "3", None, "$143,000", "150.0", None], None),
        )
        with self.assertRaisesRegex(ValueError, "missing or overlapping"):
            properties.six_column_values(page, [label, *[word for word in words if word[4] == "2"] * 2], label, groups, 0, 3)
        self.assertEqual(
            properties.six_column_values(page, [word for word in words if word[4] != "97"], label, groups, 0, 3),
            (["2", "3", "$166,667", "$143,000", "150.0", None], None),
        )
        unknown = (325, label[1], 340, label[3], "bad")
        with self.assertRaisesRegex(ValueError, "unrecognized text"):
            properties.six_column_values(
                page, [word for word in words if word[4] != "97"] + [unknown], label, groups, 0, 3
            )

    def test_estimates_malformed_active_count_only_when_opted_in_and_ratio_agrees(self):
        label = (40, 100, 50, 110, "W29")
        words = [
            label, (90, 100, 100, 110, "s2"), (125, 100, 130, 110, "2"),
            (160, 100, 200, 110, "$267,450"), (220, 100, 260, 110, "$267,450"),
            (280, 100, 300, 110, "100.0"), (330, 100, 340, 110, "99"),
        ]
        page = SimpleNamespace(rect=fitz.Rect(0, 0, 792, 612))
        groups = [{"label_anchor": 40, "anchors": [100, 130, 200, 260, 300, 340]}]

        with self.assertRaisesRegex(ValueError, "unrecognized text"):
            properties.six_column_values(page, words, label, groups, 0, 3)
        values, estimated = properties.six_column_values(page, words, label, groups, 0, 3, True)

        self.assertEqual(values, ["2", "2", "$267,450", "$267,450", "100.0", "99"])
        self.assertEqual(estimated["source_text"], "s2")
        self.assertEqual(estimated["metric"], "active_listings")
        words[5] = (280, 100, 300, 110, "50.0")
        with self.assertRaisesRegex(ValueError, "unrecognized text"):
            properties.six_column_values(page, words, label, groups, 0, 3, True)

    def test_extracts_touching_sales_and_price_as_separate_cells(self):
        document = fitz.open()
        page = document.new_page(width=792, height=612)
        page.insert_text((40, 100), "C15", fontsize=9)
        insert_right(page, 100, 100, "7")
        sales = "2"
        price = "$331,500"
        page.insert_text((130 - fitz.get_text_length(sales, fontsize=9), 100), sales + price, fontsize=9)
        for right, value in ((260, "$331,500"), (300, "28.6"), (340, "100")):
            insert_right(page, right, 100, value)
        self.addCleanup(document.close)
        words = page.get_text("words")
        label = next(word for word in words if word[4] == "C15")
        groups = [{
            "label_anchor": 40,
            "anchors": [100, 130, 130 + fitz.get_text_length(price, fontsize=9), 260, 300, 340],
        }]

        values, estimated = properties.six_column_values(page, words, label, groups, 0, 3)

        self.assertEqual(values, ["7", "2", "$331,500", "$331,500", "28.6", "100"])
        self.assertIsNone(estimated)

        cells = []
        for word in words:
            if word != label:
                cells.extend(properties.split_merged_property_cells(page, word))
        groups[0]["anchors"] = [
            word[2] + offset for word, offset in zip(cells, (10, 34, 42, 54, 35, 44))
        ]
        shifted_values, estimated = properties.six_column_values(page, words, label, groups, 0, 3)
        self.assertEqual(shifted_values, values)
        self.assertIsNone(estimated)

    def test_misaligned_unavailable_cells_are_not_assigned_as_numbers(self):
        label = (40, 100, 50, 110, "E13")
        words = [label] + [
            (right - 3, 100, right, 110, "-") for right in (75, 96, 130, 190, 250, 300)
        ]
        page = SimpleNamespace(rect=fitz.Rect(0, 0, 612, 792))
        groups = [{"label_anchor": 40, "anchors": [90, 125, 185, 245, 280, 330]}]

        values, estimated = properties.six_column_values(page, words, label, groups, 0, 3)

        self.assertEqual(values, ["-"] * 6)
        self.assertIsNone(estimated)
        words[1] = (72, 100, 75, 110, "1")
        self.assertEqual(
            properties.six_column_values(page, words, label, groups, 0, 3),
            (["1", "-", "-", "-", "-", "-"], None),
        )
        words[2] = (93, 100, 96, 110, "2")
        with self.assertRaisesRegex(ValueError, "ambiguous property column positions"):
            properties.six_column_values(page, words, label, groups, 0, 3)

    def test_estimates_a_lone_shifted_count_only_when_opted_in(self):
        label = (318, 100, 338, 110, "E09")
        page = SimpleNamespace(rect=fitz.Rect(0, 0, 612, 792))
        groups = [{"label_anchor": 318, "anchors": [358, 392, 452, 507, 541, 575]}]
        words = [label, (385, 100, 391, 110, "1")] + [
            (right - 3, 100, right, 110, "-") for right in (450, 506, 541, 575, 587)
        ]
        with self.assertRaisesRegex(ValueError, "ambiguous"):
            properties.six_column_values(page, words, label, groups, 0, 3)
        values, estimated = properties.six_column_values(page, words, label, groups, 0, 3, True)
        self.assertEqual(values, ["1", "-", "-", "-", "-", "-"])
        self.assertEqual(estimated["source_text"], "1")
        self.assertTrue(estimated["requires_district_active_total"])

    def test_handles_an_extra_unavailable_marker_without_losing_values(self):
        label = (318, 100, 335, 110, "C15")
        page = SimpleNamespace(rect=fitz.Rect(0, 0, 612, 792))
        groups = [{"label_anchor": 318, "anchors": [358, 392, 452, 507, 541, 575]}]
        words = [label] + [
            (right - 3, 100, right, 110, value)
            for right, value in zip(
                (342, 359, 391, 449, 505, 540, 575),
                ("5", "1", "$300,000", "$300,000", "20.0", "96", "-"),
            )
        ]
        values, estimated = properties.six_column_values(page, words, label, groups, 0, 3)
        self.assertEqual(values, ["5", "1", "$300,000", "$300,000", "20.0", "96"])
        self.assertIsNone(estimated)
        words[-2] = (537, 100, 540, 110, "x")
        with self.assertRaisesRegex(ValueError, "ambiguous"):
            properties.six_column_values(page, words, label, groups, 0, 3)

        words = [label] + [(right - 3, 100, right, 110, "-")
                           for right in (342, 359, 391, 449, 505, 540, 575)]
        self.assertEqual(properties.six_column_values(page, words, label, groups, 0, 3), (["-"] * 6, None))
        words[1] = (339, 100, 342, 110, "1")
        values, estimated = properties.six_column_values(page, words, label, groups, 0, 3, True)
        self.assertEqual(values, ["1", "-", "-", "-", "-", "-"])
        self.assertTrue(estimated["requires_district_active_total"])

    def test_extracts_active_cell_overlapping_label_when_sales_and_price_touch(self):
        label = (319, 100, 340, 110, "W20")
        page = SimpleNamespace(rect=fitz.Rect(0, 0, 612, 792))
        groups = [{"label_anchor": 319, "anchors": [358, 392, 452, 507, 541, 575]}]

        for active, sales, ratio in (("1", "2", "200.0"), ("-", "1", "-")):
            with self.subTest(active=active):
                overlap = (336, 100, 340, 110, active)
                merged = (352, 100, 400, 110, f"{sales}$227,000")
                words = [label, overlap, merged, (411, 100, 452, 110, "$227,000"),
                         (483, 100, 508, 110, ratio), (529, 100, 540, 110, "97")]
                split = [(352, 100, 358, 110, sales), (358, 100, 400, 110, "$227,000")]
                with patch.object(properties, "split_merged_property_cells",
                                  side_effect=lambda _page, word: split if word == merged else [word]):
                    values, estimated = properties.six_column_values(page, words, label, groups, 0, 3)
                self.assertEqual(values, [active, sales, "$227,000", "$227,000", ratio, "97"])
                self.assertIsNone(estimated)

    def test_extracts_consistently_shifted_ordered_cells(self):
        label = (40, 100, 50, 110, "C15")
        words = [label] + [
            (right - 3, 100, right, 110, value)
            for right, value in zip(
                (98, 117, 176, 226, 283, 310),
                ("7", "2", "$331,500", "$331,500", "28.6", "100"),
            )
        ]
        page = SimpleNamespace(rect=fitz.Rect(0, 0, 612, 792))
        groups = [{"label_anchor": 40, "anchors": [100, 130, 200, 260, 300, 340]}]

        values, estimated = properties.six_column_values(page, words, label, groups, 0, 3)

        self.assertEqual(values, ["7", "2", "$331,500", "$331,500", "28.6", "100"])
        self.assertIsNone(estimated)
        words[-1] = (397, 100, 400, 110, "100")
        with self.assertRaisesRegex(ValueError, "ambiguous property column positions"):
            properties.six_column_values(page, words, label, groups, 0, 3)

    def test_calibrates_closely_spaced_four_group_columns_from_published_cells(self):
        groups = [{"anchors": anchors} for anchors in (
            [82, 129, 187], [223, 268, 325], [356, 398, 453], [489, 534, 586],
        )]
        label = (30, 100, 50, 110, "W01")
        words = [(right - 3, 100, right, 110, "-") for right in (
            74, 131, 186, 207, 264, 320, 340, 396, 454, 481, 530, 585,
        )]
        page = SimpleNamespace(rect=fitz.Rect(0, 0, 612, 792))

        properties.calibrate_four_group_columns(groups, [label], words, page)

        self.assertEqual(groups[1]["anchors"], [207, 264, 320])
        self.assertEqual(groups[2]["anchors"], [340, 396, 454])
        shifted_words = words + [(195, 100, 198, 110, "-")] + [words[3]] * 3
        properties.calibrate_four_group_columns(groups, [label], shifted_words, page)
        self.assertEqual(groups[1]["anchors"][0], 207)

        with self.assertRaisesRegex(ValueError, "Cannot calibrate"):
            properties.calibrate_four_group_columns(groups, [label], words[:-1], page)

    def test_four_group_row_tolerance_keeps_shifted_cells_out_of_adjacent_rows(self):
        labels = [(30, 100, 50, 110, "W01"), (30, 109, 50, 119, "W02")]
        page = SimpleNamespace(rect=fitz.Rect(0, 0, 612, 792))

        tolerance = properties.four_group_row_tolerance(labels, page)

        self.assertGreater(tolerance, 3.7)
        self.assertLess(tolerance, 4.5)

    def test_extracts_shifted_cells_in_four_side_by_side_property_groups(self):
        document = fitz.open()
        titles = [
            ("Detached Houses", "Semi-Detached Houses", "Condo Apt.", "Link"),
            ("Condo Townhouse", "Det Condo", "Co-op Apt", "Att/Row/Twnhouse"),
        ]
        district_rows = []
        for region in ("E", "C", "N", "W"):
            page = document.new_page(width=1000, height=1000)
            for block, title_group in enumerate(titles):
                y = 70 + block * 300
                for group, title in enumerate(title_group):
                    start = 80 + group * 200
                    page.insert_text((start, y), title, fontsize=9)
                    for x, label in ((start, "Sales"), (start + 50, "Av. Price"),
                                     (start + 110, "Med. Price")):
                        page.insert_text((x, y + 20), label, fontsize=9)
                for number in (1, 2):
                    row_y = y + 40 + number * 15
                    page.insert_text((20, row_y), f"{region}{number:02}", fontsize=9)
                    for group in range(4):
                        values = (["1", "100", "100"] if block == 0 and number == 1 and group == 0
                                  else ["2", "200", "200"] if block == 0 and number == 1 and group == 1
                                  else ["-"] * 3)
                        cell_y = row_y + (4.7 if group in (1, 3) else 0)
                        for column, (offset, value) in enumerate(zip((103, 167, 238), values)):
                            if region == "E" and block == 0 and number == 2 and group == 1 and column == 2:
                                continue
                            if region == "N" and block == 1 and number == 2 and group == 2:
                                if column == 2:
                                    continue
                                if column == 0:
                                    insert_right(page, offset + group * 200 - 9, cell_y, value)
                            insert_right(page, offset + group * 200, cell_y, value)
            district_rows.extend([
                {"location": f"{region}01", "values": ["3", "500"]},
                {"location": f"{region}02", "values": ["-", "-"]},
            ])
        self.addCleanup(document.close)
        districts = {"tables": [{"metrics": ["sales", "dollar_volume"], "rows": district_rows}]}

        with patch.object(properties, "open_report", return_value=document), \
                patch.object(properties, "extract_district_tables", return_value=districts):
            result = properties.extract_tables("fixture.pdf", 2002, 7)

        semi = next(table for table in result["tables"]
                    if table["property_code"] == "semi_detached" and table["page"] == 1)
        self.assertEqual(semi["rows"][0], {"location": "E01", "values": ["2", "200", "200"]})
        self.assertEqual(semi["rows"][1], {"location": "E02", "values": ["-", "-", None]})
        self.assertEqual(result["unavailable_cells"], [{
            "page": 1, "location": "E02", "property_label": "Semi-Detached Houses", "metric": "median_price",
        }])
        north = next(table for table in result["tables"]
                     if table["page"] == 3 and table["property_code"] == "co_op_apartment")
        self.assertEqual(north["rows"][1]["values"], ["-", "-", "-"])

    def test_extracts_property_tables_and_published_column_labels(self):
        document = fitz.open()
        titles = [
            ("Detached Houses", "Semi-Detached Houses"),
            ("Townhouse Condominiums", "Condominium Apartments"),
            ("Link Houses", "Attached/Row"),
            ("Co-op Apartments", "Detached Condominiums"),
        ]
        district_rows = []
        for region in ("E", "C", "N", "W"):
            page = document.new_page(width=1000, height=1000)
            for block, pair in enumerate(titles):
                y = 70 + block * 180
                for start, title in zip((80, 520), pair):
                    page.insert_text((start, y), title, fontsize=9)
                    for x, label in ((start, "Sales"), (start + 80, "Av. Price"),
                                     (start + 180, "Med. Price")):
                        page.insert_text((x, y + 20), label, fontsize=9)
                for number in (1, 2):
                    row_y = y + 40 + number * 15
                    page.insert_text((20, row_y), f"{region}{number:02}", fontsize=9)
                    values = (["1", "100", "100", "2", "200", "200"]
                              if block == 0 and number == 1 else ["-"] * 6)
                    for right, value in zip((103, 197, 308, 543, 637, 748), values):
                        insert_right(page, right, row_y, value)
                if region == "N" and block == 0:
                    page.insert_text((20, y + 85), "N09", fontsize=9)
                    for right in (103, 197, 308, 543, 637, 748):
                        insert_right(page, right, y + 85, "-")
            district_rows.extend([
                {"location": f"{region}01", "values": ["3", "500"]},
                {"location": f"{region}02", "values": ["-", "-"]},
            ])
        self.addCleanup(document.close)
        districts = {"tables": [{"metrics": ["sales", "dollar_volume"], "rows": district_rows}]}

        with patch.object(properties, "open_report", return_value=document), \
                patch.object(properties, "extract_district_tables", return_value=districts):
            result = properties.extract_tables("fixture.pdf", 1996, 1)

        self.assertEqual(len(result["tables"]), 32)
        table = result["tables"][0]
        self.assertEqual(table["property_label"], "Detached Houses")
        self.assertEqual(table["metric_labels"], ["Sales", "Av. Price", "Med. Price"])
        self.assertEqual(table["rows"][0], {"location": "E01", "values": ["1", "100", "100"]})
        self.assertEqual(table["rows"][1], {"location": "E02", "values": ["-", "-", "-"]})
        north = next(table for table in result["tables"]
                     if table["page"] == 3 and table["property_code"] == "detached")
        self.assertEqual(north["rows"][-1], {"location": "N09", "values": ["-", "-", "-"]})


if __name__ == "__main__":
    unittest.main()
