# Google Groups

Mailing lists are moving to Google Groups in Google Workspace. In this first phase the website keeps working as before (subscriptions, archives, sending through the website), and also keeps the members of the Google group with the same address as a list in sync:

- **Sync with Google** (button on a mailing list, for people who can modify the list) shows what would change in the group, and makes the group's members match the list's subscriptions. If there is no group with the list's address, it shows an error.
- Subscribing or unsubscribing someone, by a list owner, by the member on their profile, through an unsubscribe link or through the Secretary API, adds or removes their address in the group.
- When a member's email address changes (confirmed on their profile, or pushed by Secretary), the old address is replaced by the new one in the groups of all lists they are on.

The website is the source of truth. Only group members with the `MEMBER` role are managed: owners and managers set up in Google are never removed. Members' addresses go into the group, so a member who changes their address in Google is not noticed.

If a change can't be pushed to Google, the change on the website still happens. The error is logged, and list owners see a message. Running the sync again fixes the group.

## Configuration

| Variable | Meaning |
| --- | --- |
| `GOOGLE_GROUPS_CREDENTIALS` | Path to the service account's JSON key file. Empty turns the whole feature off. |
| `GOOGLE_GROUPS_ADMIN` | Workspace admin user the service account acts as, e.g. `webcie-admin@svcover.nl`. |
| `GOOGLE_GROUPS_DOMAINS` | Comma separated domains. Only groups with an address in these domains are touched. Empty means all. **Set this when developing**, so a local database can't touch real groups. |

Put these in `.env.local` (never in `.env`), and keep the key file outside the repository.

## Setting up Google

1. In the [Google Cloud console](https://console.cloud.google.com/), create a project (or use an existing one) and enable the **Admin SDK API**.
2. Create a service account in that project and create a JSON key for it. Note the service account's **client ID** (a long number).
3. In the [Google Admin console](https://admin.google.com/), go to *Security → Access and data control → API controls → Manage domain-wide delegation*, and add the client ID with these scopes:
   ```
   https://www.googleapis.com/auth/admin.directory.group.readonly,https://www.googleapis.com/auth/admin.directory.group.member
   ```
4. `GOOGLE_GROUPS_ADMIN` must be a user with admin rights over groups (super admin, or a role with Groups privileges).
5. Create the groups in Google with the same address as the mailing lists. Groups that should get guest subscriptions (non-Workspace addresses) need *Allow members outside your organization* turned on in their settings.

Changes in the delegation settings can take a few minutes, up to a day, to apply.

## Testing locally

Automated tests use a fake Google API, so they need no account:

```bash
vendor/bin/phpunit tests/GoogleGroups
```

To test against Google, use a test domain in Workspace:

1. Set up Google as above, and in `.env.local`:
   ```
   GOOGLE_GROUPS_CREDENTIALS=/path/outside/the/repo/service-account.json
   GOOGLE_GROUPS_ADMIN=you@your-test-domain.example
   GOOGLE_GROUPS_DOMAINS=your-test-domain.example
   ```
2. In Google, create a group such as `test-list@your-test-domain.example`. Don't add members yet.
3. In the local website, create a mailing list with that exact address, and subscribe a few members and a guest.
4. Check from the command line first, without changing anything:
   ```bash
   php bin/console app:mailing-lists:google-sync test-list@your-test-domain.example --dry-run
   ```
5. Open the list on the website, click **Sync with Google**, check the preview and apply it. Check the group's members in the Admin console.
6. Try each push and check the group after each one:
   - subscribe a member and a guest as list owner, and unsubscribe them;
   - log in as a member and (un)subscribe on the profile's mailing lists tab (for an opt-out list too);
   - use an unsubscribe link (`/mailing_lists/subscription/{id}/unsubscribe`);
   - change a subscribed member's email on their profile and confirm it with the link from the email (with `MAILER_DSN=null://null` the email isn't sent, so take the token from the `email_confirmation_tokens` table, or use a mail catcher such as Mailpit).
7. Create a list with an address that has no group, and check that the sync shows an error and that subscribing still works.

The console command can also sync all managed lists at once with `--all`, which is useful for big lists that would take too long in the browser.

## Next phase

Not done yet: creating groups from the website, moving archives and sending to Google, and turning off the website's own mail handling.
