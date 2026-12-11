# Support Mail Piping

Let customers open and reply to tickets **by email** — they email your support
address and it becomes a ticket automatically, and their email replies land on
the right ticket.

## How it works

PNLCS checks a mailbox on a schedule (every 5 minutes). For each new message:

- A reply whose subject contains `[Ticket #123456]` is added to that ticket.
- Anything else opens a **new ticket**.

Outgoing ticket emails already carry the `[Ticket #TID]` marker, so customer
replies thread correctly.

## Set it up

**Setup → Ticket Departments → (edit a department) → Mail Import**

Fill in the mailbox this department should read:

| Field | Example |
|-------|---------|
| Protocol | IMAP (recommended) or POP3 |
| Host | your mail provider's IMAP or POP3 server |
| Port | `993` (IMAP SSL) / `995` (POP3 SSL) |
| Encryption | SSL or STARTTLS |
| Username | the support mailbox, for example `support@example.com` |
| Password | the mailbox password |
| Folder | `INBOX` |

Options:

- **Delete after import** — remove messages from the mailbox once processed
  (recommended for POP3).
- **Accept unknown senders** — create tickets from people who don't yet have a
  client account (useful for presales). Off by default.

Enable **mail import** for the department and save.

## Safety built in

- **Auto-replies and bounces** (out-of-office, mailer-daemon, no-reply) are
  ignored, so you never get a ticket loop.
- The department's own address is skipped.
- A message that fails to process is left in the mailbox and retried next run.

## Requirements

- A dedicated support mailbox you can connect to over IMAP/POP3.
- PHP's `imap` extension. The Docker image has it; on your own server install
  `php8.4-imap` (Ubuntu, ondrej PPA) or `php-imap` (AlmaLinux/Rocky, Remi).
  Debian 13 does not package it. Without it the import logs
  `the PHP imap extension is not installed` and does nothing; the rest of
  PNLCS does not need it.

## Tickets without an account, and deleting tickets

Tickets do not only come from signed-in customers. The public **Contact Us**
form opens a ticket for anybody who fills it in, and mail import does the same
for unknown senders when you allow them. These tickets have no client account
behind them, so they are also where spam collects.

- **Support → Tickets → Only tickets without an account** lists just those.
- Tick tickets in the list (or the box in the header for the whole page) and
  press **Delete selected**. A single ticket has a **Delete** button on its
  page.
- Deleting removes the ticket with its replies, notes and attachments. It
  cannot be undone, and it needs the **manage tickets** permission.

To keep spam out in the first place, switch on reCAPTCHA for the contact form
and the ticket form (**Setup → General Settings → reCAPTCHA**) and fill in the
**Ticket Spam Filter**.

## Staff answering by email

Staff who are told about a department's tickets (**Setup → Staff Management**:
the departments ticked on each member of staff, with **Email new tickets in
these departments** switched on) can answer a ticket by replying to that
notification, without opening the panel. Switch it on under **Setup → General
Settings → Notifications → Mail Configuration → Let staff answer tickets by
replying to the notification email**. It is off by default.

What it needs:

- The ticket's department has an **email address**, and that mailbox is
  imported (above).
- The member of staff has a role that may **reply to tickets**. Others in the
  department still get the notification, but cannot answer it by email.
- The mailbox accepts **plus addressing** and keeps the full address in a
  header. Google Workspace does. A self-hosted Postfix needs
  `recipient_delimiter = +`. Without it, replies never arrive.

How it works:

- Each staff copy of a ticket email has its own `Reply-To`:
  `support+a<staff id>.<ticket number>.<signature>@example.com`. The signature
  is made from the application key and is valid for that one member of staff
  on that one ticket.
- A reply that arrives at a valid address is posted as that member of staff:
  the ticket becomes **Answered** and the customer is emailed, exactly as if
  it had been typed on the ticket page. Attachments follow the same limits as
  any imported mail.
- Only the text above `--- Reply above this line ---` is published. The quoted
  notification and anything under it are removed. The reply also ends at the
  first quoted line (`>`) or signature delimiter (`-- `), so write the answer
  above any quoted text.
- **Signatures.** A signature below the quoted text, or after a `-- ` line, is
  never published. For mail clients that put it above the quoted text with no
  such line, the reply ends at the first line that is exactly one of: the member
  of staff's name on their staff account, the name their email is sent under,
  or the first line of the signature saved on their staff account. A signature
  that opens with none of those is published; set the saved signature's first
  line to match it. A greeting such as
  "Best," above the name stays. In Gmail, unticking **Insert signature before
  quoted text in replies** (Settings → General → Signature) puts the signature
  where it is always removed.
- An image inside the text (a signature logo) is not attached to the published
  reply unless the reply itself still shows an image; real attachments always
  are.
- A reply whose first line is `#note` is saved as an **internal note** instead.
  Nobody is emailed. Files attached to it are not kept; the note says so.
- If the importer cannot be sure what the reply is, the whole text is saved as
  an internal note rather than shown to the customer. That happens when the
  quoted text was deleted altogether, when the answer is written between the
  quoted lines, when the reply is empty, when a quoted mail header is left
  above the marker (some mail clients in languages other than English), or
  when the text contains a signed reply address. **The sender is emailed** at
  the address on their staff account, saying the reply was not sent and how
  to send it. The mail log records it as `staff_reply_held`.

What to know before switching it on:

- **The sender address is never trusted.** Only the signed address is. A mail
  that merely claims to be from a member of staff is handled like any other
  mail.
- **Forwarding a staff notification hands over reply rights for that ticket**
  to whoever receives it, until the ticket is closed. It gives no access to
  the panel and to no other ticket.
- **A closed ticket refuses emailed staff replies.** Reopen it in the panel
  first.
- **Reply rights are checked again when the reply arrives.** A member of staff
  who has since been disabled, taken off the department, or moved to a role
  that may not reply to tickets is refused, even with an old notification.
- A reply with an address that fails the check (altered, for another ticket,
  for a closed ticket, from a member of staff who may no longer answer it, or
  sent while the feature is off) is rejected. The sender gets no bounce. It is
  recorded in the ticket mail log (the `ticket_mail_logs` table)
  with the status `rejected_staff_token:<ticket number>`. It never opens a new
  ticket. Accepted ones are recorded as `staff_reply_added`,
  `staff_note_added` (asked for with `#note`) or `staff_reply_held` (kept as a
  note because it could not be published safely), with the ticket number and
  the staff id.
- Staff copies are sent to that member of staff alone: the copy-to addresses
  and the customer's contacts are not copied on them. The shared company
  address still receives its notification, without a signed address.
- Changing the application key invalidates every address already sent.
