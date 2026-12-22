# FileMaker Forms for WordPress

Define forms in FileMaker or JSON, lay them out in the WordPress block editor, and send submissions to FileMaker or store them in WordPress.

[Compatible connections](#compatible-connections) · [Connect FileMaker](#connect-filemaker) · [Gutenberg](#add-and-configure-a-form-in-gutenberg) · [JSON contracts](#json-contracts-and-manual-import) · [Stored data](#stored-data) · [Contributing](#contributing) · [Support](#supporting-the-project) · [License](#license-and-disclaimer)

## Compatible connections

| Connector | Bring form definitions into WordPress | Send submissions to FileMaker |
| --- | --- | --- |
| **FileMaker Data API** | Run a catalogue script in a layout context or use the form assistant. | Create a record through a layout, with the option to run a script afterward. |
| **FileMaker OData** | Run a catalogue script or use the form assistant. | Insert into a table or send the submission JSON directly to a script. |
| **FileMaker ODBC** | Use the form assistant with an existing DSN, or import catalogue JSON manually. | Insert mapped values into a table through the DSN. |

You can also import catalogue JSON without a connection to FileMaker.

## Connect FileMaker

The plug-in declares WordPress 6.3+ and PHP 8.1+ as minimums. Install a prepared plug-in ZIP through **Plugins → Add New Plugin → Upload Plugin**, then activate **FileMaker Forms**.

> [!IMPORTANT]
> The plug-in requires its production Composer dependencies at runtime. If you download GitHub’s source ZIP, run `composer install --no-dev --prefer-dist --optimize-autoloader` in the extracted plug-in directory before installing it. Include the resulting `vendor/` directory when packaging the plug-in. Compiled editor assets are already in the source snapshot.

Open **Settings → FileMaker Forms → Connections → Add connection**. Use an account with access to the FileMaker files and objects the form needs. Set the connection to **Enabled**, save it, and use **Test saved connection** before configuring a form.

### Data API

1. Select **FileMaker Data API** and enter the HTTPS server URL, for example `https://filemaker.example.com`. Supply the FileMaker credentials, save, then test with the hosted file name, for example `ContactDemo`.
2. In **Sync forms → Script**, choose that connection and set **FileMaker database** to `ContactDemo`, **Layout** to `WebForms_API`, and **Script** to `ExportWebForms`. Save the setup and click **Sync forms** to fetch the catalogue.
3. In **Forms → Destination**, choose **Layout**, select the layout that receives submissions, and map fields such as `email` → `Email`. Use **Layout + Script** when FileMaker should run a script after record creation.

### OData

1. Select **FileMaker OData** and enter `https://filemaker.example.com`. Supply the credentials, save, and test with `ContactDemo`.
2. In **Sync forms → Script**, choose that connection and enter `ContactDemo` and a script such as `ExportWebForms`. Leave **Layout** empty. Save and sync.
3. In **Forms → Destination**, choose **Table** and map the fields to a table such as `WebEnquiries`. To hand processing to FileMaker, use **Script only** with a script such as `ReceiveWebForm`. It receives the full JSON envelope and must return a result containing the same request ID.

### ODBC

1. Configure the FileMaker ODBC driver and a DSN on the WordPress server. PHP needs the PDO ODBC driver. In **Connections**, select **FileMaker ODBC**, set **ODBC DSN** to a name such as `ContactBridge`, and enter the FileMaker database name configured for that DSN. Leave the HTTPS URL empty.
2. Save and test, then open **Sync forms** and use the **Assistant** to select the file, table, and fields. Review and save the draft form.
3. In **Forms → Destination**, choose the ODBC connection and the destination table, map the fields, and save.

## Add and configure a form in Gutenberg

1. In **Settings → FileMaker Forms → Forms**, review the form and its submission destination, then choose **Activate form**.
2. In the WordPress page editor, insert **FileMaker Form** and select the form under **Form definition**.
3. Click **Insert all inputs** or add **FileMaker Input** blocks individually. Keep all required fields inside the form and add a **FileMaker Submit** block.
4. Use the form block’s **Submission settings** to set success, rejection, and error messages. Publish the page, submit a sample response, and check **Journal** and the destination.

## JSON contracts and manual import

| Document kind | What it carries |
| --- | --- |
| `fm_forms.catalogue` | Versioned form definitions, field types, localized labels, and validation rules. |
| `fm_forms.submission` | Request ID, form key and revision, locale, timestamp, and answers. |
| `fm_forms.result` | Outcome for a submission, tied to its request ID. |

The [v1 schema](contracts/v1/contracts.schema.json) and [example payloads](tests/Fixtures/Contracts/examples.json) show the exact document structures. **JSON Validator** in the plug-in settings can check a document before import.

To add a form manually, open **Settings → FileMaker Forms Manual Import**, create or select a manual source, and paste a complete catalogue such as this one:

```json
{
  "kind": "fm_forms.catalogue",
  "schema_version": 1,
  "forms": [
    {
      "key": "contact",
      "revision": 1,
      "default_locale": "en_US",
      "name": { "en_US": "Contact" },
      "fields": [
        {
          "key": "email",
          "type": "email",
          "label": { "en_US": "Email" },
          "required": true
        }
      ]
    }
  ]
}
```

Click **Preview changes** and then **Apply reviewed import**. The new form starts as a draft. Review its destination and activate it under **Forms** before publishing it on a page.

> [!IMPORTANT]
> When updating a manual source, include every form that should remain available from that source. The preview shows which definitions will be added, updated, or retired.

## Stored data

WordPress stores the form catalogue, saved destinations, and submission journal. Named FileMaker credentials are encrypted using PHP Sodium and the site’s WordPress authentication keys.

When local inbox delivery is enabled, WordPress stores the answers and the form definition used at submission time. A failed FileMaker delivery does not switch to local storage. Local retention applies to new entries, with expired entries erased by WordPress cron.

> [!WARNING]
> Uninstall removes saved FileMaker credentials and preserves form definitions, local answers, and non-secret settings. Automatic retention cleanup stops while the plug-in is inactive or removed.

## Contributing

This repository hosts release snapshots.  
Contributions are integrated into development and included in subsequent snapshots.  
Open a GitHub issue with the WordPress and PHP versions, the connector used, and steps to reproduce with sample data.

## Supporting the project

Free to use.  
If FileMaker Forms is useful to your work, voluntary support or sponsorship is welcome. [Contact Lion Business](mailto:contact@lionbusiness.ch).

**Support is optional and does not change the license or access to the source.**

## License and disclaimer

See [LICENSE](LICENSE) for the terms that apply to this snapshot.

FileMaker Forms is an independent project and is provided as is.  
Test form delivery and retention in your environment before using the plug-in with production data.