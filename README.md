# mpp

A Laravel application using Livewire 4.

## Setup

Install PHP and JavaScript dependencies, initialize the local SQLite database, and build frontend assets:

```bash
composer setup
```

Start the development server and asset watcher:

```bash
composer dev
```

Run the tests with `composer test`.

The application uses file-based caching and synchronous job execution.
Database cache and queue tables are not installed; restore their migrations
before enabling database-backed caching, queues, failed jobs, or job batching.
File cache and locks are local to the server unless storage is shared.

## Authentication

Laravel Fortify provides registration, sign-in, password recovery, and email
verification. Users must verify their email before accessing the application.
Configure a working Laravel mail transport and sender address for verification
and password reset messages. The `log` mail transport writes messages to the
application log instead of delivering them.

## Market data schema

The market data migrations create reference tables for locations, property types,
and metric definitions, along with reports and individual market statistics.
Each statistic records its report, source labels, period, population scope, and
availability. Canonical references can remain unset until a historical value is
verified; figures from different reports can be retained as separate revisions.

The schema also supports price ranges, historical location mappings, property
classification schemes, original data sources, and report sections. Each
statistic and section identifies its report and source page. Mortgage terms
and seasonal adjustment can be recorded per statistic.

## TRREB report import

The importer downloads and retains original PDFs on the private `local` disk,
then imports the monthly property-type tables (pages 7–24) as individual
statistics. It checks report dates, table headings, geographic coverage and
price arithmetic; an unsupported layout is archived but not imported.

```bash
python3 -m venv .venv
.venv/bin/python -m pip install -r requirements-import.txt
php artisan market:import-trreb --from=2020-01 --to=2026-11
php artisan market:import-trreb --from=2000-01 --to=2014-12
php artisan market:import-trreb-legacy --from=1996-01 --to=2011-06
php artisan market:import-trreb-legacy-properties --from=1996-01 --to=2011-06
php artisan market:estimate-trreb-legacy-ratios --from=1996-01 --to=2011-06
php artisan market:import-trreb-all-home --from=2011-07 --to=2014-12
php artisan market:import-trreb-all-home --from=2015-01 --to=2026-11
php artisan market:import-trreb-hpi --from=2015-01 --to=2026-11
php artisan market:import-trreb-price-ranges --from=2015-01 --to=2026-11
php artisan market:import-trreb-historical --from=2011-07 --to=2026-11
php artisan market:import-trreb-economic --from=2011-07 --to=2026-11
php artisan market:import-trreb-notes --from=2011-07 --to=2026-11
php artisan market:reconcile-trreb-references
```

For the earlier five-year batch, use `--from=2015-01 --to=2019-12`.
Historical reports use a different property-table order and report average DOM,
which is stored separately from the newer average LDOM metric. Dashes and
missing cells remain unavailable rather than being interpreted as zero.
For supported estimates in older property tables, add `--allow-estimates` to
the legacy property import command. Estimated observations have
`value_status = estimated`; the section content retains the original source
text and the reason for the estimate. Without the flag, estimates are rejected.
When a property's printed district label is inferred to be incorrect,
`source_location_label` retains the printed label and
`inferred_location_label` holds the estimated label. For property charts, use
the inferred label when present and otherwise the source label; consult the
section content for the evidence and uncertainty.

When published district totals conflict with the property rows,
`--allow-estimates --correct-district-totals` stores property-derived estimates
alongside, not in place of, the published totals. Published district values
use `source_table = legacy_single_family_districts`; estimates use
`legacy_single_family_districts_property_estimates` and
`value_status = estimated`. Charts should select the estimate for a matching
report, district and metric when available, rather than sum both records.
The estimates assume sales dashes mean zero, and active-listing dashes with
no sales contribute zero. Volumes and average prices are approximate because
the property averages are rounded. The section content records the published
values and assumptions.

The January 2006 W29 detached row is absent from the source. Its recoverable
values are estimated from district totals and the other property rows, and
stored under `legacy_single_family_properties_estimated`; its median price
remains unavailable. Include that source table
alongside `legacy_single_family_properties` when charting property breakdowns.

The ratio estimation command can estimate missing property sale-to-list ratios
by reversing a sales-weighted district average when the property sales counts
match the district count and every other sold property type has a ratio. These
are assumptions, not recovered source values. Section content records the
supporting figures and a rounding-only range; this range excludes source errors
and estimated-count uncertainty and can be very wide. Sales-to-active ratios
remain unavailable when their inputs cannot be determined.

All reports from January 1996 through December 2014 are archived.
Property tables are imported for July 2011–December 2014 (42 reports).
For January 1996–June 2011 (186 reports), monthly single-family district
aggregate tables and property-type breakdowns are imported for all 186 reports.
Thirty-six reports contain 129 unextractable or absent property cells, recorded
as unavailable and identified in their section content. Other sections for January 1996–June 2011
have not yet been imported. The tables preserve historical
district labels without assuming they match current boundaries. Older
`Listed` and `Re-runs` columns are kept distinct from newer listing metrics.
The `legacy_district_tables_imported` status indicates this partial import,
not a complete report.
For July 2011–December 2014, all-home tables are imported for all 42 reports,
price ranges and historical tables for 41 each, HPI for 35, and economic
indicators and notes for all 42.
Price ranges for November 2011 failed validation. July–October 2011 all-home
tables do not publish the later SNLR and months-of-inventory columns; these
metrics are not invented. The seven reports from July 2011–January 2012 have a
shorter layout and their HPI pages are absent. October 2011 historical tables
remain unimported because a full-year summary is labelled "Year-to-Date" and
its year is unclear in the source. Some older PDFs contain malformed color
profiles or fonts; the importer displays PDF-library warnings. Some 2009–2011 reports also
produce warnings about potentially lost or mispositioned text. Structural and
arithmetic checks passed, and selected rows were compared with the PDFs, but
the affected tables have not been independently checked in full.

Use `--python=/path/to/python` to select another interpreter. PyMuPDF is
available under AGPL or a commercial licence; review its terms before
distribution. Confirm the applicable source terms before importing reports.

Runs can be repeated safely for the same PDF. Changed PDFs are stored as
separate report versions. `property_tables_imported` means these tables were
imported, **not** that the report is complete; `archived` means extraction
failed and needs attention. Failures are printed and produce a non-zero exit
status.

The all-home importer stores monthly and year-to-date tables from pages 3–6;
the HPI importer stores indices, benchmark prices and annual changes from
pages 25–26 using a separate HPI property classification. The price-range
importer stores page 2 sales by price band and property type, plus the
published sales, share and average-price summaries. The historical importer
stores annual and monthly sales and average prices from page 25 or 27,
retaining each report's revisions separately. The economic importer stores dated indicators
and mortgage rates from page 1; the notes importer stores the numbered notes
from page 25 or 27. These importers operate on archived PDFs, verify their
checksums and track completed sections per report.

Price ranges use inclusive published bounds; an open-ended range has no upper
bound. Blank cells remain unavailable, not zero. Some source tables contain
published price-band counts that do not add up to their published summary:
the importer preserves both and records warnings in the section content.
The tables do not specify a geographic label, so their statistics use
`Not specified` as a placeholder rather than an inferred location.
The all-home SNLR and months-of-inventory trends are 12-month moving averages.

Economic indicators retain their published reference month or quarter and
mortgage term; they are not assigned to the report month by default. Some
reports give a reference period later than the report month: those values are
preserved and flagged in the section content for review.

Run the reconciliation command after importing reports or additional sections.
It links reviewed location labels and aliases to canonical locations without
changing the original labels or overwriting existing references. Unspecified or
ambiguous labels remain unlinked and are reported by the command. Geographic
parents and historical boundary equivalence are not inferred.
The linked data source identifies the TRREB Market Watch publication, not
necessarily the original provider of each figure; the report's source URL
and archived PDF remain available through `report_id`.

For the currently archived January 2015–November 2026 reports, HPI and notes
were imported for all 143 reports; all-home and price-range tables for 142
each; historical tables for 87; and economic indicators for 141. The remaining
sections are:

- May 2022 all-home: overlapping PDF text layers make extraction ambiguous.
- November 2020 price ranges: a displayed summary value is not available as
  extractable text.
- July 2015–December 2019 historical tables: overlapping text layers contain
  conflicting values.
- December 2020 and December 2021 historical tables: displayed values are not
  available as extractable text.
- September 2020 and May 2022 economic indicators: ambiguous or missing source
  text prevents complete extraction.

The February 2021 economic panel prints January 2020 as its inflation
reference period. The printed date is preserved and flagged for review.

The imports perform structural and arithmetic checks but are not an
independent visual verification of every value. Page 1 summaries and
commentary and charts remain in the PDFs and have not yet been imported as
structured data. Some totals appear on both area and Toronto-district pages,
so consumers must not sum duplicate source rows.
