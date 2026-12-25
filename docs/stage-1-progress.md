# Stage 1 progress (not complete)

## Done, API only

- Registration with company creation, sign-in, sign-out (cookie sessions)
- Several companies per person, chosen with `X-Organisation-Id`
- Seven staff roles with permissions, staff suspension, protection of the last owner
- Branches, legal entities, append-only activity log
- Row level security on every new tenant table, with two read-only policies that let a signed-in
  user list their own companies before choosing one

CI: 82 API tests passed (184 assertions), 12 browser tests (still the Stage 0 screens).

## Not done yet

- Team invitations, email verification, password reset, multi-factor sign-in
- Staff profiles, teams, custom roles, onboarding steps, editing legal entities
- Sign-in events in the activity log
- All web screens and role dashboards
- OpenAPI entries and generated types for the new endpoints

## Known limits

- Registration says when an email address is already taken.
- Property and portfolio assignments wait for those records (Stage 2).
