# Quote Auto Followups Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.1.0] - 2026-12-10

### Added

- Automatic follow-ups (payment reminders) of unpaid overdue customer invoices, by a second hourly scheduled job "Invoice Auto Followups": standard and down payment invoices, validated, without any partial payment, sent to the invoice's "Customer invoice contact" contacts with the invoice PDF attached
- "Invoices" tab in the module setup, with its own settings (enable/disable, maximum, delays counted from the due date, start date on the due date, emails per run, sending hours and working days, sender, email template, blind carbon copy)
- Default "Invoice payment reminder" email template created on activation, and the `__QAF_DAYS_OVERDUE__` substitution variable
- Invoice extrafields: "Do not follow up", "Nb follow-ups", "Last follow-up", "Last follow-up error", "Next follow-up". They are named `qafinv_*` (quote ones are `qaf_*`), so Dolibarr does not copy a quote's follow-up data to the invoice created from it
- "Follow up by email" button on the invoice card
- Permissions to see follow-up information, send follow-ups manually and change follow-up settings of an invoice
- "Next follow-up" extrafield on quotes, which can be shown, sorted and filtered in the quote list
- "Do not follow up quotes" and "Do not follow up invoices" checkboxes on third parties, to turn off the automatic follow-ups of a customer. Visible to users allowed to change follow-up settings

### Changed

- The "Next follow-up" line of the quote card is now a stored extrafield, updated by the scheduled job every hour, when the quote changes and when the setup is saved. It is empty when the quote is not followed up automatically.
- A "Follow-up status" line on the quote and invoice cards tells whether follow-ups are active or overdue, or why they stopped (signed, expired, partially paid, maximum reached...). It warns when there is no recipient contact with a valid email, before a follow-up fails because of it
- A new quote or invoice starts with empty follow-up fields and follow-ups on, including when it is cloned ("Do not follow up" included)
- Module renamed "Auto Followups (quotes & invoices)" (technical name, settings and data unchanged)
- The setup page is split in "Quotes" and "Invoices" tabs

### Upgrade

- Disable and re-enable the module after updating it, to create the new extrafields, scheduled job, permissions and email template. Existing quote settings and data are kept.

## [1.0.0] - 2026-10-16

Initial version

### Added

- Automatic follow-up emails of validated quotes, with the quote PDF attached, sent to the quote's "Customer contact follow-up" contacts by an hourly scheduled job
- Module setup: enable/disable, maximum number of follow-ups, list of delays, start date, maximum emails per run, sending hours and working days, sender address, email template (native Dolibarr templates), blind carbon copy
- Default "Quote follow-up" email template created on activation
- Email template language variants chosen from the language of the follow-up contact, else of the third party, else of their country
- Quote extrafields: "Do not follow up", "Sent to customer on", "Nb follow-ups", "Last follow-up", "Last follow-up error"
- "Follow up by email" button and "Next follow-up" information on the quote card
- Agenda events for every follow-up sent or failed, linked to the quote and its third party
- Permissions to see follow-up information, send follow-ups manually and change follow-up settings of a quote
