# Stage 1 progress (not complete)

## Done, with screens

- Registration with company creation, sign-in, sign-out, password reset by email
- Team invitations by email, role changes, suspension, protection of the last owner
- Several companies per person, with a company switcher
- Email address confirmation, required before inviting people
- Two-step sign-in with an authenticator app and single-use recovery codes
- Company name, branches (add and archive), legal entities (add), activity log
- Overview with live totals, limited by permission
- Row level security on every new tenant table, with two read-only policies that let a signed-in
  user list their own companies before choosing one

CI: 101 API tests (294 assertions), the web tests from Stage 0, and 12 browser runs including
email confirmation, invite, join, password reset and two-step sign-in.

## Not done yet

- Staff profiles, teams, custom roles, guided onboarding
- Editing legal entities and renaming branches on screen
- Sign-in events in the activity log
- A dashboard for each role: every role currently gets the same overview, filtered by permission
- Component tests for the new screens

## Known limits

- Registration says when an email address is already taken.
- The authenticator key is typed or opened by link; there is no QR code.
- Losing both the authenticator and the recovery codes needs manual help; there is no
  administrator reset yet.
- Two-step sign-in is optional for every role.
- Expired invitations stay under "Pending", marked expired, until revoked or sent again.
- Only the seven default roles exist; they cannot be customised yet.
- Screens have not been reviewed by eye. CI attaches screenshots (artifact `screenshots`).
- Property and portfolio assignments wait for those records (Stage 2).
