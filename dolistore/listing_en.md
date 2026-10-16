Title: Quote Auto Followups

Short description:
Automatically follow up on your quotes by email, with the PDF attached, on the schedule you choose. Follow-ups stop as soon as the quote is signed, refused, billed or expired. Every email is recorded in the quote's agenda.

========================================================================

# Automatic follow-ups for commercial proposals

**Features**
---

Adds automatic email follow-ups for validated commercial proposals (quotes) in Dolibarr. No quote is left without an answer, and you no longer need to track follow-ups by hand.

- A scheduled job runs every hour. It sends a follow-up email, with the **quote PDF attached**, to the quote's contacts that have the **"Customer contact follow-up"** role.
- **Follow-up delays** are set as a list of days (e.g. `7,15,30`). They are counted from the date the quote was sent to the customer, or else from its validation date. The **"Sent to customer on"** field is filled in automatically when the quote is sent by email from Dolibarr. You can also enter it by hand if the quote was sent another way (other mail client, post…).
- Follow-ups **stop automatically** when:
  - the quote is signed, refused or billed;
  - its validity end date has passed;
  - the maximum number of follow-ups is reached;
  - **"Do not follow up"** is checked on the quote.
- A **start date** is set when the module is activated, so older quotes are not all followed up at once.
- Several settings let you **schedule the emails**: maximum number of emails per run, sending hours, Monday to Friday only.
- The **sender** can be the company email, the default sending email, a sender profile or the sales representative following the quote. A **blind carbon copy** can be sent to the sales representative or to a fixed address.
- The email uses a **native Dolibarr email template** of type "Commercial proposals". A default template is created on activation. All the standard substitution variables are available, plus variables specific to the module: follow-up number, online signature link, validity end date, etc.
- **Emails can be multilingual**: create one template per language. The module picks the contact's language, else the third party's, else the language of their country. The attached PDF is generated in the same language.
- A **"Follow up by email"** button on the quote card sends a follow-up manually. The card also shows the date of the **next follow-up**, or why none is planned.
- Every follow-up, sent or failed (missing contact, invalid email…), creates an **Agenda event** linked to the quote and the third party. The last error is shown in the **"Last follow-up error"** field, which you can add as a column of the quote list.
- **Dedicated permissions** control three actions: see follow-up information, send follow-ups manually, change the follow-up settings of a quote.

**Prerequisites**
---

- The **Commercial proposals**, **Agenda** and **Scheduled jobs** modules must be enabled, and scheduled jobs must actually run (cron).
- A valid sender email address must be configured in Dolibarr.

**Demo**
---

Try this module on our Dolibarr demo server: https://dolidemo.m34d.com

**Compatibility**
---

- Dolibarr v21 to v24
- PHP >= 7.4

**Language**
---

English, French

**License**
---

GNU GPL v3

**Support and assistance by M34D**
---

Having trouble with installation, configuration, connection, etc.? Contact us and we will help you: https://m34d.com/contact
