import { lazy, Suspense, type ReactNode } from 'react';
import { Routes, Route } from 'react-router';
import { AuthProvider } from '@/contexts/AuthContext';
import { ThemeProvider } from '@/contexts/ThemeContext';
import { ProtectedRoute } from '@/components/ProtectedRoute';
import { Layout } from '@/components/Layout';
import { Toaster } from '@/components/ui/toast';
import { ErrorBoundary } from '@/components/ErrorBoundary';
import { PageSpinner } from '@/components/PageSpinner';
import { LoginPage } from '@/pages/LoginPage';
import { RequirePermission } from '@/components/RequirePermission';

const HomePage = lazy(() => import('@/pages/HomePage').then((m) => ({ default: m.HomePage })));
const StaffPage = lazy(() => import('@/pages/StaffPage').then((m) => ({ default: m.StaffPage })));
const RolesPage = lazy(() => import('@/pages/RolesPage').then((m) => ({ default: m.RolesPage })));
const BranchesPage = lazy(() => import('@/pages/BranchesPage').then((m) => ({ default: m.BranchesPage })));
const SettingsPage = lazy(() => import('@/pages/SettingsPage').then((m) => ({ default: m.SettingsPage })));
const ActivityPage = lazy(() => import('@/pages/ActivityPage').then((m) => ({ default: m.ActivityPage })));
const ProductsPage = lazy(() => import('@/pages/ProductsPage').then((m) => ({ default: m.ProductsPage })));
const PriceListsPage = lazy(() => import('@/pages/PriceListsPage').then((m) => ({ default: m.PriceListsPage })));
const LabelsPage = lazy(() => import('@/pages/LabelsPage').then((m) => ({ default: m.LabelsPage })));
const ProductImportPage = lazy(() => import('@/pages/ProductImportPage').then((m) => ({ default: m.ProductImportPage })));
const SuppliersPage = lazy(() => import('@/pages/SuppliersPage').then((m) => ({ default: m.SuppliersPage })));
const CatalogSetupPage = lazy(() => import('@/pages/CatalogSetupPage').then((m) => ({ default: m.CatalogSetupPage })));
const StockPage = lazy(() => import('@/pages/StockPage').then((m) => ({ default: m.StockPage })));
const StockCheckPage = lazy(() => import('@/pages/StockCheckPage').then((m) => ({ default: m.StockCheckPage })));
const ExpiryPage = lazy(() => import('@/pages/ExpiryPage').then((m) => ({ default: m.ExpiryPage })));
const StockLevelsPage = lazy(() => import('@/pages/StockLevelsPage').then((m) => ({ default: m.StockLevelsPage })));
const AdjustmentsPage = lazy(() => import('@/pages/AdjustmentsPage').then((m) => ({ default: m.AdjustmentsPage })));
const OpeningStockPage = lazy(() => import('@/pages/OpeningStockPage').then((m) => ({ default: m.OpeningStockPage })));
const StockLedgerPage = lazy(() => import('@/pages/StockLedgerPage').then((m) => ({ default: m.StockLedgerPage })));
const NotFoundPage = lazy(() => import('@/pages/NotFoundPage').then((m) => ({ default: m.NotFoundPage })));

/** Lazy page behind its permission (from `lib/navigation.ts`). */
const page = (path: string, element: ReactNode) => (
  <RequirePermission path={path}>
    <Suspense fallback={<PageSpinner />}>{element}</Suspense>
  </RequirePermission>
);

export default function App() {
  return (
    <ThemeProvider>
      <AuthProvider>
        <Toaster>
          <ErrorBoundary>
            <Routes>
              <Route path="/login" element={<LoginPage />} />
              <Route path="/" element={<ProtectedRoute><Layout /></ProtectedRoute>}>
                <Route index element={page('/', <HomePage />)} />
                <Route path="products" element={page('/products', <ProductsPage />)} />
                <Route path="price-lists" element={page('/price-lists', <PriceListsPage />)} />
                <Route path="labels" element={page('/labels', <LabelsPage />)} />
                <Route path="import" element={page('/import', <ProductImportPage />)} />
                <Route path="suppliers" element={page('/suppliers', <SuppliersPage />)} />
                <Route path="catalogue-setup" element={page('/catalogue-setup', <CatalogSetupPage />)} />
                <Route path="stock" element={page('/stock', <StockPage />)} />
                <Route path="stock-check" element={page('/stock-check', <StockCheckPage />)} />
                <Route path="expiry" element={page('/expiry', <ExpiryPage />)} />
                <Route path="stock-levels" element={page('/stock-levels', <StockLevelsPage />)} />
                <Route path="adjustments" element={page('/adjustments', <AdjustmentsPage />)} />
                <Route path="opening-stock" element={page('/opening-stock', <OpeningStockPage />)} />
                <Route path="stock-ledger" element={page('/stock-ledger', <StockLedgerPage />)} />
                <Route path="staff" element={page('/staff', <StaffPage />)} />
                <Route path="roles" element={page('/roles', <RolesPage />)} />
                <Route path="branches" element={page('/branches', <BranchesPage />)} />
                <Route path="settings" element={page('/settings', <SettingsPage />)} />
                <Route path="activity" element={page('/activity', <ActivityPage />)} />
                <Route path="*" element={<Suspense fallback={<PageSpinner />}><NotFoundPage /></Suspense>} />
              </Route>
            </Routes>
          </ErrorBoundary>
        </Toaster>
      </AuthProvider>
    </ThemeProvider>
  );
}
