# The API, for a connected website

Base: `/api/v1`. Send the key as `Authorization: Bearer <key>`. The key decides the organisation.

Issue one on the server. The key prints once, on standard output, and nothing else does:

```bash
php cron/console.php api-key:create 1 "rsresearch.my signup form" contacts:write,lists:write,suppressions:read
php cron/console.php api-key:revoke 1 <key id>
```

Give a key only the scopes its job needs. The three above can add people and read who opted out;
they cannot read the contact list.

| Call | Scope | What it does |
| --- | --- | --- |
| `POST /contacts` | `contacts:write` | Adds or updates somebody by email. Safe to repeat. |
| `POST /lists/{slug}/contacts` | `lists:write` | Puts a contact on a list that already exists. Safe to repeat. |
| `GET /suppressions?since=&page=` | `suppressions:read` | Who has opted out or bounced since a moment, oldest first. |

## Reporting consent

```json
{
  "email": "person@example.test",
  "consent": {
    "status": "granted",
    "consent_type": "express",
    "consent_text": "the exact sentence they agreed to",
    "consented_at": "2026-12-24T10:15:00+08:00",
    "source_reference": "where it was collected"
  }
}
```

`meta.consent` in the answer says what became of it:

| Value | Meaning |
| --- | --- |
| `recorded` | Added to the consent history. |
| `already_granted` | They had already agreed. Nothing was added. |
| `refused_opted_out` | The last thing they said was no. That stands. |
| `refused_suppressed` | The address unsubscribed, complained, bounced or was blocked. That stands. |
| `not_reported` | The request carried no consent. |

Check `data.suppressed` as well: a new contact can have an address that opted out before.
