# Stage 1 summary (ready for review)

The roadmap's test for this stage is that all isolation and permission tests pass. They do.

## Done, with screens

- Registration with company creation, sign-in, sign-out, password reset by email
- Team invitations by email, role changes, suspension, protection of the last owner
- Several companies per person, with a company switcher
- Email address confirmation, required before inviting people
- Two-step sign-in with an authenticator app and single-use recovery codes
- Company name, branches (add, rename, archive), legal entities (add, edit name and country;
  the base currency is fixed), activity log
- Custom roles (add, change, delete). Nobody can grant, assign or remove more access than they
  hold. Default roles are read-only and take their permissions from code.
- Staff profiles (job title, phone, branch), managed by whoever manages the team
- Teams (add, change, delete). Teams group people and grant no access.
- Guided onboarding after registration (legal entity and first branch; either can be skipped)
- Sign-in and sign-out entries in each company's activity log, for companies the session opens
- Component tests for onboarding, staff profile and teams
- Two-step sign-in is required for the Company Owner, Company Administrator and Accountant
  roles (`apps/api/config/security.php`). Until it is on, only the company summary is readable.
- Sessions can be revoked: "sign out other sessions" for yourself, "end sessions" for a member
  (which applies to this company), and automatically on password reset or turning two-step on
- Company Owner and Administrator dashboard: live totals, setup checklist, recent activity
- Other roles see their role names and the totals they are permitted to see
- Row level security on every new tenant table, with two read-only policies that let a signed-in
  user list their own companies before choosing one

CI: 115 API tests (378 assertions), 15 web tests, and 12 browser runs including onboarding,
email confirmation, custom role, invite, join, staff profile, team, password reset and two-step sign-in.

## Deferred to later stages

- Property and portfolio assignments for staff (brief section 18): need those records (Stage 2)
- Tenant and Property Owner roles and portals (Stage 7); Super Administrator (Stage 9)
- Dashboards for the other roles (Stages 2 to 8)
- Tax rates, listed under the organisation API: with accounting (Stage 5A)
- Strict Content Security Policy, backups and restore tests: production hardening (Stage 11)

## Known limits

- Registration says when an email address is already taken.
- The authenticator key is typed or opened by link; there is no QR code.
- Losing both the authenticator and the recovery codes needs manual help; there is no
  administrator reset yet.
- Failed sign-in attempts are not recorded.
- Expired invitations stay under "Pending", marked expired, until revoked or sent again.
- Default roles cannot be changed; a company adds a custom role instead.
- Screens have not been reviewed by eye. CI attaches screenshots (artifact `screenshots`).
- Component tests cover onboarding, staff profile and teams, not every Stage 1 screen.
