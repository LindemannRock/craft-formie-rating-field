# Exporting data

Take the ratings out of the Control Panel and into a report or spreadsheet. From any form's statistics page you can export a high-level summary, every raw response, or a by-group breakdown — as Excel, CSV, or JSON.

## What you'll use it for

- A summary of every rating field for a monthly report
- The raw responses for your own analysis in a spreadsheet
- A per-group breakdown to compare products or locations
- Feeding rating data into another system as JSON

## Export from a form

On a form's [statistics page](statistics.md), open the **Export** menu. You need the Formie Rating **Export statistics** permission and either Formie's global submission-view permission or submission access to that particular form. The export honors your current **date range**, **site**, and **group by** selections, and includes these sections:

On a multi-site install, **All Sites** means all sites the signed-in user can currently edit. The same live site boundary applies to Summary, Raw Responses, By Group, and single-group exports; it never expands a limited user's export to non-editable sites.

| Section | One row per… | Contains |
|---------|--------------|----------|
| **Summary** | rating field | Total responses, NPS score with promoter/passive/detractor counts and percentages, average, median, most common — whichever apply to the field's type (inapplicable cells show `—`). |
| **Raw Responses** | submission | Submission date, submission ID, site, then a column for each rating field. |
| **By Group** | group value represented by any Rating field | A field-independent **Submissions Count** for every valid submission in the group, plus each Rating field's metrics where that field has responses. Missing field/group metrics stay blank. Only included when a **Group By** field is selected. |

![The Export menu on a form's statistics page](../images/exporting-export-menu.webp)

## Formats

| Format | What you get |
|--------|--------------|
| **Excel** | One workbook with a sheet per section (Summary / Raw Responses / By Group). |
| **CSV** | A ZIP containing one CSV per section. |
| **JSON** | A single nested file with all sections. |

Which formats appear in the menu is controlled by the `exports` config key — see [Configuration](../get-started/configuration.md#base-display-and-export-overrides).

Use **Raw Responses** for calculations with individual scores, including zero and half points. **Summary** keeps averages, medians and NPS scores numeric. Excel preserves field and group labels like `12.00` as text.

## Export a single group

When you drill into one group's submissions (from the grouped view), that page has its own **Export** that downloads just those submissions. The group, date-range, and site filters are applied before the row cap, including for Entries and Categories groups. CSV and Excel use Formie's field-aware export text, while JSON keeps Formie's structured representation for fields that provide one.

The literal group value `0` is a valid group. Its drill-down and every enabled export format preserve it as data rather than treating it as a missing value.

The same two permission layers apply; a direct export request for an unauthorized form returns HTTP 403. If file generation fails, the download is stopped, the failure is logged, and the Control Panel shows an error instead of an incomplete file.

## Export row caps

Raw Responses and single-group exports hydrate a full submission for every row, which is memory-intensive on high-volume forms. The **Max Export Rows** setting (default `50,000`) caps each export; when the cap is hit, the export is truncated and a warning is logged. For a single-group export, unrelated form submissions do not consume the cap.

Set the limit to `0` for unlimited exports — only if your PHP `memory_limit` is generous. See [Configuration](../get-started/configuration.md#interface-interface-tab).

## Next steps

- [Statistics](statistics.md) — the dashboard the exports come from
- [Caching](caching.md) — keep the underlying numbers fast and current
