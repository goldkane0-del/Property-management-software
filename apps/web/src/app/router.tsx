import { createBrowserRouter, type RouteObject } from 'react-router';
import { InspectionPage } from '../features/maintenance/InspectionPage';
import { InspectionsPage } from '../features/maintenance/InspectionsPage';
import { MaintenancePage } from '../features/maintenance/MaintenancePage';
import { BankingPage } from '../features/banking/BankingPage';
import { AccountingPage } from '../features/accounting/AccountingPage';
import { PaymentReturnPage } from '../features/billing/PaymentReturnPage';
import { PortalPage } from '../features/portal/PortalPage';
import {
  AcceptInvitationPage,
  AcceptPortalInvitationPage,
} from '../features/auth/AcceptInvitationPage';
import { LoginPage } from '../features/auth/LoginPage';
import { ForgotPasswordPage, ResetPasswordPage } from '../features/auth/PasswordPages';
import { RegisterPage } from '../features/auth/RegisterPage';
import { SecurityPage } from '../features/auth/SecurityPage';
import { VerifyEmailPage } from '../features/auth/VerifyEmailPage';
import { ActivityPage } from '../features/company/ActivityPage';
import { OnboardingPage } from '../features/company/OnboardingPage';
import { OverviewPage } from '../features/company/OverviewPage';
import { SettingsPage } from '../features/company/SettingsPage';
import { BillingPage } from '../features/billing/BillingPage';
import { DocumentsPage } from '../features/document/DocumentsPage';
import { LeasePage } from '../features/lease/LeasePage';
import { LeasesPage } from '../features/lease/LeasesPage';
import { ApplicationsPage } from '../features/people/ApplicationsPage';
import { OwnersPage, TenantsPage } from '../features/people/PeoplePage';
import { OwnerPage, TenantPage } from '../features/people/PersonPage';
import { PortfoliosPage } from '../features/property/PortfoliosPage';
import { PropertiesPage } from '../features/property/PropertiesPage';
import { PropertyPage } from '../features/property/PropertyPage';
import { StatusPage } from '../features/system-status/StatusPage';
import { TeamPage } from '../features/team/TeamPage';
import { AppShell } from '../layouts/AppShell';
import { NotFoundPage } from './NotFoundPage';
import { RouteError } from './RouteError';

// The component gallery exists in development builds only.
const developmentRoutes: RouteObject[] = import.meta.env.DEV
  ? [
      {
        path: 'gallery',
        lazy: async () => ({
          Component: (await import('../features/gallery/GalleryPage')).GalleryPage,
        }),
      },
    ]
  : [];

export const router = createBrowserRouter([
  {
    path: '/',
    ErrorBoundary: RouteError,
    children: [
      { path: 'login', Component: LoginPage },
      { path: 'register', Component: RegisterPage },
      { path: 'forgot-password', Component: ForgotPasswordPage },
      { path: 'reset-password', Component: ResetPasswordPage },
      { path: 'accept-invitation', Component: AcceptInvitationPage },
      { path: 'accept-portal-invitation', Component: AcceptPortalInvitationPage },
      { path: 'portal', Component: PortalPage },
      { path: 'verify-email', Component: VerifyEmailPage },
      { path: 'status', Component: StatusPage },
      { path: 'payment-return', Component: PaymentReturnPage },
      ...developmentRoutes,
      {
        Component: AppShell,
        children: [
          { index: true, Component: OverviewPage },
          { path: 'onboarding', Component: OnboardingPage },
          { path: 'properties', Component: PropertiesPage },
          { path: 'properties/:id', Component: PropertyPage },
          { path: 'portfolios', Component: PortfoliosPage },
          { path: 'documents', Component: DocumentsPage },
          { path: 'leases', Component: LeasesPage },
          { path: 'leases/:id', Component: LeasePage },
          { path: 'accounting', Component: AccountingPage },
          { path: 'maintenance', Component: MaintenancePage },
          { path: 'inspections', Component: InspectionsPage },
          { path: 'inspections/:id', Component: InspectionPage },
          { path: 'billing', Component: BillingPage },
          { path: 'banking', Component: BankingPage },
          { path: 'owners', Component: OwnersPage },
          { path: 'owners/:id', Component: OwnerPage },
          { path: 'tenants', Component: TenantsPage },
          { path: 'tenants/:id', Component: TenantPage },
          { path: 'applications', Component: ApplicationsPage },
          { path: 'team', Component: TeamPage },
          { path: 'settings', Component: SettingsPage },
          { path: 'activity', Component: ActivityPage },
          { path: 'security', Component: SecurityPage },
        ],
      },
      { path: '*', Component: NotFoundPage },
    ],
  },
]);
