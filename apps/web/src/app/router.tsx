import { createBrowserRouter, type RouteObject } from 'react-router';
import { StatusPage } from '../features/system-status/StatusPage';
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
    Component: AppShell,
    ErrorBoundary: RouteError,
    children: [
      { index: true, Component: StatusPage },
      ...developmentRoutes,
      { path: '*', Component: NotFoundPage },
    ],
  },
]);
