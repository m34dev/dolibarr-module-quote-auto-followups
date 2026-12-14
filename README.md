# Auto Followups (quotes & invoices) for [Dolibarr ERP & CRM](https://www.dolibarr.org)

## Features

Automatic follow-ups for commercial proposals (quotes) and unpaid customer invoices in Dolibarr. Quotes and invoices have separate settings, on the "Quotes" and "Invoices" tabs of the module setup.

### Quotes

- A scheduled job sends a follow-up email, with the quote PDF attached, to the contacts having the "Customer contact follow-up" role on each validated quote whose follow-up is due.
- Follow-ups stop when the quote is signed, refused or billed, when its validity date has passed, when the maximum number of follow-ups is reached, or when "Do not follow up" is checked on the quote.
- Delays are a list of days (e.g. `7,15,30`), counted from the date the quote was sent to the customer ("Sent to customer on", filled automatically when the quote is sent by email from Dolibarr, or entered by hand), else from its validation date.
- The number of emails per run, the sending hours and working days are configurable.
- Every follow-up, sent or failed (missing contact, missing email, ...), is recorded as an agenda event of the quote. The last error is also shown in the "Last follow-up error" field, available as a column of the quote list.
- A "Follow up by email" button on the quote card sends a follow-up manually.
- The email uses a native Dolibarr email template of type "Commercial proposals" (a default one is created on activation), with the standard substitution variables.
- Emails in several languages: create one template per language with the same label and set its Language field. When multi-language support is enabled (`MAIN_MULTILANGS`), the variant used is the one matching the default language of the first follow-up contact, else of the third party, else the language of the contact's or third party's country (falling back to the main language, e.g. `es_ES` for `es_MX`, then to the variant without language). The attached PDF is generated in the same language.
- A "Next follow-up" field shows the date of the next automatic follow-up on the quote card and as a column of the quote list (empty when the quote is no longer followed up). It is updated every hour by the scheduled job, when the quote changes and when the setup is saved. A "Follow-up status" line on the card tells whether follow-ups are active or overdue, or why they stopped. It also warns when the quote has no "Customer contact follow-up" contact with a valid email, before a follow-up fails because of it (for invoices: no "Customer invoice contact").
- A new quote starts with follow-ups on and no follow-up history, including when it is cloned: follow-up fields are not copied.
- Dedicated permissions: see follow-up information, send follow-ups manually, change follow-up settings of a quote.

### Invoices

- A second scheduled job sends a payment reminder, with the invoice PDF attached, to the contacts having the "Customer invoice contact" role on each unpaid overdue invoice whose follow-up is due.
- Only standard and down payment invoices, validated, without any partial payment (payment, credit note or down payment used) are followed up. Follow-ups stop when the invoice is paid, partially paid or abandoned, when the maximum number of follow-ups is reached, or when "Do not follow up" is checked on the invoice.
- Invoice follow-up fields have their own names (`qafinv_*`, quotes use `qaf_*`), so an invoice created from a quote never gets the quote's follow-up data. A cloned invoice starts with empty follow-up fields too ("Do not follow up" included).
- Delays are a list of days (e.g. `3,10,20`): the 1st follow-up is due that many days after the due date of the invoice, the next ones after the previous follow-up.
- A start date (set to the activation day) excludes invoices due before it, so the existing overdue invoices are not all followed up at once.
- Same features as quotes otherwise: sending hours and batch size, sender, BCC, native email template of type "Invoices" (a default one is created on activation) with language variants, agenda events, "Last follow-up error", "Next follow-up" and "Follow-up status", "Follow up by email" button, dedicated permissions.
- Useful substitution variables: `__AMOUNT_FORMATTED__`, `__AMOUNT_REMAIN_FORMATTED__`, `__DATE_DUE_YMD__`, `__QAF_DAYS_OVERDUE__`, `__ONLINE_PAYMENT_URL__`.

### Third parties

- Two checkboxes on the third party, "Do not follow up quotes" and "Do not follow up invoices", turn off the automatic follow-ups of all its quotes or invoices (e.g. public bodies, key accounts, customers on a payment plan). The "Follow up by email" button still works. Only users allowed to change the follow-up settings of quotes (resp. invoices) see and change them; the "Follow-up status" line of the quote or invoice tells when the customer opted out.

### Ideas for later

- One reminder email per customer listing all its overdue invoices, instead of one email per invoice.
- Follow-ups of partially paid invoices (reminder of the remaining amount) and of replacement invoices.
- Do not follow up an invoice while a direct debit is in progress: a direct debit request still pending, or included in a direct debit order not yet credited (Dolibarr tables `prelevement_demande` and `prelevement_bons`). Until the order is credited, the invoice has no payment and looks unpaid. The payment method "Direct debit" alone would not stop follow-ups, as nobody collects the money if no request was made.

### Prerequisites

- Dolibarr 21 to 24
- Modules Commercial proposals, Agenda and Scheduled jobs enabled, with scheduled jobs actually running (cron)
- Module Invoices enabled, for invoice follow-ups
- A valid sender email address configured in Dolibarr

## Module installation

Prerequisites: You must have Dolibarr ERP & CRM software installed. You can download it from [Dolibarr.org](https://www.dolibarr.org).
You can also get a ready-to-use instance in the cloud from https://saas.dolibarr.org

### Download the module

You can download the module package from the official Dolibarr marketplace [Dolistore](https://www.dolistore.com)

### From the ZIP file and GUI interface

If the module is a ready-to-deploy zip file, so with a name `module_quoteautofollowups-1.0.0.zip` (e.g., when downloading it from a marketplace like [Dolistore](https://www.dolistore.com)),
go to menu `Home> Setup> Modules> Deploy external module` and upload the zip file.

<!--

Note: If this screen tells you that there is no "custom" directory, check that your setup is correct:

- In your Dolibarr installation directory, edit the `htdocs/conf/conf.php` file and check that the following lines are not commented:

    ```php
    //$dolibarr_main_url_root_alt ...
    //$dolibarr_main_document_root_alt ...
    ```

- Uncomment them if necessary (delete the leading `//`) and assign the proper value according to your Dolibarr installation

    For example :

    - UNIX:
        ```php
        $dolibarr_main_url_root_alt = '/custom';
        $dolibarr_main_document_root_alt = '/var/www/Dolibarr/htdocs/custom';
        ```

    - Windows:
        ```php
        $dolibarr_main_url_root_alt = '/custom';
        $dolibarr_main_document_root_alt = 'C:/My Web Sites/Dolibarr/htdocs/custom';
        ```
-->

<!--

### From a GIT repository

Clone the repository in `$dolibarr_main_document_root_alt/quoteautofollowups`

```shell
cd ....../custom
git clone git@github.com:gitlogin/quoteautofollowups.git quoteautofollowups
```

-->

### Upgrading

After updating the module, disable and re-enable it (Setup > Modules) so that new extrafields, scheduled jobs, permissions and email templates are created. Settings and data are kept.

### Final steps

Using your browser:

  - Log into Dolibarr as a super-administrator
  - Go to "Setup"> "Modules"
  - You should now be able to find and enable the module

## Translations

Translations can be completed manually by editing files in the module directories under `langs`.

## License

GNU GPLv3
