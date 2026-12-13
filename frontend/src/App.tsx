import { lazy, Suspense, type ReactNode } from 'react';
import { Routes, Route } from 'react-router';
import { AuthProvider } from '@/contexts/AuthContext';
import { ThemeProvider } from '@/contexts/ThemeContext';
import { ProtectedRoute } from '@/components/ProtectedRoute';
import { Layout } from '@/components/Layout';
import { Toaster } from '@/components/ui/toast';
import { ConfirmHost } from '@/components/ConfirmHost';
import { ErrorBoundary } from '@/components/ErrorBoundary';
import { PageSpinner } from '@/components/PageSpinner';
import { LoginPage } from '@/pages/LoginPage';
import { RequirePermission } from '@/components/RequirePermission';

const HomePage = lazy(() => import('@/pages/HomePage').then((m) => ({ default: m.HomePage })));
const StaffPage = lazy(() => import('@/pages/StaffPage').then((m) => ({ default: m.StaffPage })));
const RolesPage = lazy(() => import('@/pages/RolesPage').then((m) => ({ default: m.RolesPage })));
const DevicesPage = lazy(() => import('@/pages/DevicesPage').then((m) => ({ default: m.DevicesPage })));
const BranchesPage = lazy(() => import('@/pages/BranchesPage').then((m) => ({ default: m.BranchesPage })));
const SettingsPage = lazy(() => import('@/pages/SettingsPage').then((m) => ({ default: m.SettingsPage })));
const GuideSlidesPage = lazy(() => import('@/pages/GuideSlidesPage').then((m) => ({ default: m.GuideSlidesPage })));
const GuidePage = lazy(() => import('@/pages/GuidePage').then((m) => ({ default: m.GuidePage })));
const HowItWorksPage = lazy(() => import('@/pages/HowItWorksPage').then((m) => ({ default: m.HowItWorksPage })));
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
const SetupPage = lazy(() => import('@/pages/SetupPage').then((m) => ({ default: m.SetupPage })));
const SetupShopPage = lazy(() => import('@/pages/SetupShopPage').then((m) => ({ default: m.SetupShopPage })));
const SetupCataloguePage = lazy(() => import('@/pages/SetupCataloguePage').then((m) => ({ default: m.SetupCataloguePage })));
const SetupOpeningStockPage = lazy(() => import('@/pages/SetupOpeningStockPage').then((m) => ({ default: m.SetupOpeningStockPage })));
const SetupBranchesPage = lazy(() => import('@/pages/SetupBranchesPage').then((m) => ({ default: m.SetupBranchesPage })));
const SetupBackStorePage = lazy(() => import('@/pages/SetupBackStorePage').then((m) => ({ default: m.SetupBackStorePage })));
const SetupStickersPage = lazy(() => import('@/pages/SetupStickersPage').then((m) => ({ default: m.SetupStickersPage })));
const SetupStaffPage = lazy(() => import('@/pages/SetupStaffPage').then((m) => ({ default: m.SetupStaffPage })));
const SetupBalancesPage = lazy(() => import('@/pages/SetupBalancesPage').then((m) => ({ default: m.SetupBalancesPage })));
const SetupTillPage = lazy(() => import('@/pages/SetupTillPage').then((m) => ({ default: m.SetupTillPage })));
const BackStorePage = lazy(() => import('@/pages/BackStorePage').then((m) => ({ default: m.BackStorePage })));
const ShelfCountPage = lazy(() => import('@/pages/ShelfCountPage').then((m) => ({ default: m.ShelfCountPage })));
const StockLevelsPage = lazy(() => import('@/pages/StockLevelsPage').then((m) => ({ default: m.StockLevelsPage })));
const AdjustmentsPage = lazy(() => import('@/pages/AdjustmentsPage').then((m) => ({ default: m.AdjustmentsPage })));
const OpeningStockPage = lazy(() => import('@/pages/OpeningStockPage').then((m) => ({ default: m.OpeningStockPage })));
const StockLedgerPage = lazy(() => import('@/pages/StockLedgerPage').then((m) => ({ default: m.StockLedgerPage })));
const GrnsPage = lazy(() => import('@/pages/GrnsPage').then((m) => ({ default: m.GrnsPage })));
const GrnPage = lazy(() => import('@/pages/GrnPage').then((m) => ({ default: m.GrnPage })));
const ReorderPage = lazy(() => import('@/pages/ReorderPage').then((m) => ({ default: m.ReorderPage })));
const PurchaseOrdersPage = lazy(() => import('@/pages/PurchaseOrdersPage').then((m) => ({ default: m.PurchaseOrdersPage })));
const PurchaseOrderPage = lazy(() => import('@/pages/PurchaseOrderPage').then((m) => ({ default: m.PurchaseOrderPage })));
const PurchaseReturnsPage = lazy(() => import('@/pages/PurchaseReturnsPage').then((m) => ({ default: m.PurchaseReturnsPage })));
const VouchersPage = lazy(() => import('@/pages/VouchersPage').then((m) => ({ default: m.VouchersPage })));
const ChartOfAccountsPage = lazy(() => import('@/pages/ChartOfAccountsPage').then((m) => ({ default: m.ChartOfAccountsPage })));
const AccountLedgerPage = lazy(() => import('@/pages/AccountLedgerPage').then((m) => ({ default: m.AccountLedgerPage })));
const PayExpensesPage = lazy(() => import('@/pages/PayExpensesPage').then((m) => ({ default: m.PayExpensesPage })));
const PaySupplierPage = lazy(() => import('@/pages/PaySupplierPage').then((m) => ({ default: m.PaySupplierPage })));
const FixedAssetsPage = lazy(() => import('@/pages/FixedAssetsPage').then((m) => ({ default: m.FixedAssetsPage })));
const ExpensesPage = lazy(() => import('@/pages/ExpensesPage').then((m) => ({ default: m.ExpensesPage })));
const SupplierInvoicesPage = lazy(() => import('@/pages/SupplierInvoicesPage').then((m) => ({ default: m.SupplierInvoicesPage })));
const WithholdingPage = lazy(() => import('@/pages/WithholdingPage').then((m) => ({ default: m.WithholdingPage })));
const VouchersToPostPage = lazy(() => import('@/pages/VouchersToPostPage').then((m) => ({ default: m.VouchersToPostPage })));
const SettlementsPage = lazy(() => import('@/pages/SettlementsPage').then((m) => ({ default: m.SettlementsPage })));
const ProfitLossPage = lazy(() => import('@/pages/ProfitLossPage').then((m) => ({ default: m.ProfitLossPage })));
const BalanceSheetPage = lazy(() => import('@/pages/BalanceSheetPage').then((m) => ({ default: m.BalanceSheetPage })));
const BankReconciliationPage = lazy(() => import('@/pages/BankReconciliationPage').then((m) => ({ default: m.BankReconciliationPage })));
const CashBankPage = lazy(() => import('@/pages/CashBankPage').then((m) => ({ default: m.CashBankPage })));
const TrialBalancePage = lazy(() => import('@/pages/TrialBalancePage').then((m) => ({ default: m.TrialBalancePage })));
const AccountsSettingsPage = lazy(() => import('@/pages/AccountsSettingsPage').then((m) => ({ default: m.AccountsSettingsPage })));
const SupplierBalancesPage = lazy(() => import('@/pages/SupplierBalancesPage').then((m) => ({ default: m.SupplierBalancesPage })));
const SupplierLedgerPage = lazy(() => import('@/pages/SupplierLedgerPage').then((m) => ({ default: m.SupplierLedgerPage })));
const PosPage = lazy(() => import('@/pages/PosPage').then((m) => ({ default: m.PosPage })));
const SalesPage = lazy(() => import('@/pages/SalesPage').then((m) => ({ default: m.SalesPage })));
const BackupPage = lazy(() => import('@/pages/BackupPage').then((m) => ({ default: m.BackupPage })));
const DealsPage = lazy(() => import('@/pages/DealsPage').then((m) => ({ default: m.DealsPage })));
const DiscountApprovalsPage = lazy(() => import('@/pages/DiscountApprovalsPage').then((m) => ({ default: m.DiscountApprovalsPage })));
const VoidsPage = lazy(() => import('@/pages/VoidsPage').then((m) => ({ default: m.VoidsPage })));
const DayEndPage = lazy(() => import('@/pages/DayEndPage').then((m) => ({ default: m.DayEndPage })));
const CashClosingPage = lazy(() => import('@/pages/CashClosingPage').then((m) => ({ default: m.CashClosingPage })));
const CustomersPage = lazy(() => import('@/pages/CustomersPage').then((m) => ({ default: m.CustomersPage })));
const CustomerAccountPage = lazy(() => import('@/pages/CustomerAccountPage').then((m) => ({ default: m.CustomerAccountPage })));
const ReceivablesPage = lazy(() => import('@/pages/ReceivablesPage').then((m) => ({ default: m.ReceivablesPage })));
const TillSettingsPage = lazy(() => import('@/pages/TillSettingsPage').then((m) => ({ default: m.TillSettingsPage })));
const ReportsPage = lazy(() => import('@/pages/ReportsPage').then((m) => ({ default: m.ReportsPage })));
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
          <ConfirmHost />
          <ErrorBoundary>
            <Routes>
              <Route path="/login" element={<LoginPage />} />
              <Route path="/" element={<ProtectedRoute><Layout /></ProtectedRoute>}>
                <Route index element={page('/', <HomePage />)} />
                <Route path="pos" element={page('/pos', <PosPage />)} />
                <Route path="sales" element={page('/sales', <SalesPage />)} />
                <Route path="backups" element={page('/backups', <BackupPage />)} />
                <Route path="deals" element={page('/deals', <DealsPage />)} />
                <Route path="approvals" element={page('/approvals', <DiscountApprovalsPage />)} />
                <Route path="voids" element={page('/voids', <VoidsPage />)} />
                <Route path="cash-closing" element={page('/cash-closing', <CashClosingPage />)} />
                <Route path="day-end" element={page('/day-end', <DayEndPage />)} />
                <Route path="customers" element={page('/customers', <CustomersPage />)} />
                <Route path="customers/:id" element={page('/customers', <CustomerAccountPage />)} />
                <Route path="receivables" element={page('/receivables', <ReceivablesPage />)} />
                <Route path="till-settings" element={page('/till-settings', <TillSettingsPage />)} />
                <Route path="products" element={page('/products', <ProductsPage />)} />
                <Route path="price-lists" element={page('/price-lists', <PriceListsPage />)} />
                <Route path="labels" element={page('/labels', <LabelsPage />)} />
                <Route path="import" element={page('/import', <ProductImportPage />)} />
                <Route path="suppliers" element={page('/suppliers', <SuppliersPage />)} />
                <Route path="catalogue-setup" element={page('/catalogue-setup', <CatalogSetupPage />)} />
                <Route path="stock" element={page('/stock', <StockPage />)} />
                <Route path="stock-check" element={page('/stock-check', <StockCheckPage />)} />
                <Route path="expiry" element={page('/expiry', <ExpiryPage />)} />
                <Route path="shelf-count" element={page('/shelf-count', <ShelfCountPage />)} />
                <Route path="back-store" element={page('/back-store', <BackStorePage />)} />
                <Route path="setup" element={page('/setup', <SetupPage />)} />
                <Route path="setup/shop" element={page('/setup/shop', <SetupShopPage />)} />
                <Route path="setup/catalogue" element={page('/setup/catalogue', <SetupCataloguePage />)} />
                <Route path="setup/opening-stock" element={page('/setup/opening-stock', <SetupOpeningStockPage />)} />
                <Route path="setup/till" element={page('/setup/till', <SetupTillPage />)} />
                <Route path="setup/branches" element={page('/setup/branches', <SetupBranchesPage />)} />
                <Route path="setup/back-store" element={page('/setup/back-store', <SetupBackStorePage />)} />
                <Route path="setup/stickers" element={page('/setup/stickers', <SetupStickersPage />)} />
                <Route path="setup/staff" element={page('/setup/staff', <SetupStaffPage />)} />
                <Route path="setup/balances" element={page('/setup/balances', <SetupBalancesPage />)} />
                <Route path="stock-levels" element={page('/stock-levels', <StockLevelsPage />)} />
                <Route path="adjustments" element={page('/adjustments', <AdjustmentsPage />)} />
                <Route path="opening-stock" element={page('/opening-stock', <OpeningStockPage />)} />
                <Route path="stock-ledger" element={page('/stock-ledger', <StockLedgerPage />)} />
                <Route path="grns" element={page('/grns', <GrnsPage />)} />
                <Route path="grns/:id" element={page('/grns', <GrnPage />)} />
                <Route path="reorder" element={page('/reorder', <ReorderPage />)} />
                <Route path="purchase-orders" element={page('/purchase-orders', <PurchaseOrdersPage />)} />
                <Route path="purchase-orders/:id" element={page('/purchase-orders', <PurchaseOrderPage />)} />
                <Route path="purchase-returns" element={page('/purchase-returns', <PurchaseReturnsPage />)} />
                <Route path="supplier-balances" element={page('/supplier-balances', <SupplierBalancesPage />)} />
                <Route path="supplier-balances/:id" element={page('/supplier-balances', <SupplierLedgerPage />)} />
                <Route path="supplier-balances/:id/pay" element={page('/supplier-balances', <PaySupplierPage />)} />
                <Route path="vouchers" element={page('/vouchers', <VouchersPage />)} />
                <Route path="accounts" element={page('/accounts', <ChartOfAccountsPage />)} />
                <Route path="accounts/:id" element={page('/accounts', <AccountLedgerPage />)} />
                <Route path="trial-balance" element={page('/trial-balance', <TrialBalancePage />)} />
                <Route path="settlements" element={page('/settlements', <SettlementsPage />)} />
                <Route path="vouchers-to-post" element={page('/vouchers-to-post', <VouchersToPostPage />)} />
                <Route path="fixed-assets" element={page('/fixed-assets', <FixedAssetsPage />)} />
                <Route path="expenses" element={page('/expenses', <ExpensesPage />)} />
                <Route path="expenses/pay/:id" element={page('/expenses', <PayExpensesPage />)} />
                <Route path="supplier-invoices" element={page('/supplier-invoices', <SupplierInvoicesPage />)} />
                <Route path="withholding" element={page('/withholding', <WithholdingPage />)} />
                <Route path="profit-loss" element={page('/profit-loss', <ProfitLossPage />)} />
                <Route path="balance-sheet" element={page('/balance-sheet', <BalanceSheetPage />)} />
                <Route path="cash-bank" element={page('/cash-bank', <CashBankPage />)} />
                <Route path="bank-reconciliation" element={page('/bank-reconciliation', <BankReconciliationPage />)} />
                <Route path="accounts-settings" element={page('/accounts-settings', <AccountsSettingsPage />)} />
                <Route path="reports" element={page('/reports', <ReportsPage />)} />
                <Route path="guide" element={page('/guide', <GuidePage />)} />
                <Route path="guide/slides" element={page('/guide', <GuideSlidesPage />)} />
                <Route path="how-it-works" element={page('/how-it-works', <HowItWorksPage />)} />
                <Route path="staff" element={page('/staff', <StaffPage />)} />
                <Route path="roles" element={page('/roles', <RolesPage />)} />
                <Route path="branches" element={page('/branches', <BranchesPage />)} />
                <Route path="devices" element={page('/devices', <DevicesPage />)} />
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
