# Stage 1 progress (not complete)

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

## Known limits

- Registration says when an email address is already taken.
- The authenticator key is typed or opened by link; there is no QR code.
- Losing both the authenticator and the recovery codes needs manual help; there is no
  administrator reset yet.
- Failed sign-in attempts are not recorded.
- Expired invitations stay under "Pending", marked expired, until revoked or sent again.
- Default roles cannot be changed; a company adds a custom role instead.
- Dashboards for the other roles belong to the stages that introduce their work (2 to 8), per
  the roadmap.
- Screens have not been reviewed by eye. CI attaches screenshots (artifact `screenshots`).
- Property and portfolio assignments wait for those records (Stage 2).
