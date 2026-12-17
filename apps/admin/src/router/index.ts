import type { UserManager } from "oidc-client-ts";
import { createRouter, createWebHistory, type RouteLocationNormalized, type RouterHistory } from "vue-router";
import { LOGIN_SERVER_MESSAGE, reportLoginProblem } from "@/auth/loginProblem";
import { getUserManager } from "@/auth/userManager";
import { installListMemory } from "@/composables/listMemory";
import { can, type Permission } from "@/auth/permissions";
import { canExportAny } from "@/csv/csvExport";
import { canImportAny } from "@/csv/csvImport";
import AppLayout from "@/layout/AppLayout.vue";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import AuthCallbackView from "@/views/AuthCallbackView.vue";
import CategoriesView from "@/views/CategoriesView.vue";
import CustomerDetailView from "@/views/CustomerDetailView.vue";
import CustomersView from "@/views/CustomersView.vue";
import DashboardView from "@/views/DashboardView.vue";
import DeliveryMethodFormView from "@/views/DeliveryMethodFormView.vue";
import ContentBannerFormView from "@/views/ContentBannerFormView.vue";
import ContentBannersView from "@/views/ContentBannersView.vue";
import ContentPageFormView from "@/views/ContentPageFormView.vue";
import ContentPagesView from "@/views/ContentPagesView.vue";
import ContentSectionFormView from "@/views/ContentSectionFormView.vue";
import ContentSectionsView from "@/views/ContentSectionsView.vue";
import DeliveryMethodsView from "@/views/DeliveryMethodsView.vue";
import DiscountCodeFormView from "@/views/DiscountCodeFormView.vue";
import DiscountCodesView from "@/views/DiscountCodesView.vue";
import ExportsView from "@/views/ExportsView.vue";
import ImportsView from "@/views/ImportsView.vue";
import InventoryView from "@/views/InventoryView.vue";
import InvoiceDetailView from "@/views/InvoiceDetailView.vue";
import InvoicesView from "@/views/InvoicesView.vue";
import OrderDetailView from "@/views/OrderDetailView.vue";
import OrderDetailsFormView from "@/views/OrderDetailsFormView.vue";
import OrdersView from "@/views/OrdersView.vue";
import AuditLogView from "@/views/AuditLogView.vue";
import PaymentRefundsView from "@/views/PaymentRefundsView.vue";
import ReturnRequestDetailView from "@/views/ReturnRequestDetailView.vue";
import ReturnRequestsView from "@/views/ReturnRequestsView.vue";
import ReviewsView from "@/views/ReviewsView.vue";
import ProductDetailView from "@/views/ProductDetailView.vue";
import ProductFormView from "@/views/ProductFormView.vue";
import ProductsView from "@/views/ProductsView.vue";
import PromotionFormView from "@/views/PromotionFormView.vue";
import PromotionsView from "@/views/PromotionsView.vue";
import ShopSettingsView from "@/views/ShopSettingsView.vue";
import StockTransferDetailView from "@/views/StockTransferDetailView.vue";
import StockTransferFormView from "@/views/StockTransferFormView.vue";
import StockTransfersView from "@/views/StockTransfersView.vue";
import LoginSettingsView from "@/views/LoginSettingsView.vue";
import NotificationsView from "@/views/NotificationsView.vue";
import ProfileView from "@/views/ProfileView.vue";
import StaffMemberView from "@/views/StaffMemberView.vue";
import StaffFormView from "@/views/StaffFormView.vue";
import StaffView from "@/views/StaffView.vue";
import ReportsSalesView from "@/views/ReportsSalesView.vue";
import SystemView from "@/views/SystemView.vue";
import WarehousesView from "@/views/WarehousesView.vue";
import RoleDetailView from "@/views/RoleDetailView.vue";
import RoleFormView from "@/views/RoleFormView.vue";
import RolesView from "@/views/RolesView.vue";
import FilterableParametersView from "@/views/FilterableParametersView.vue";

type SessionManager = Pick<UserManager, "getUser" | "signinRedirect">;

/**
 * A screen of a list (and the card of a customer, with the list of its orders): a return to it shows the page, the
 * parameters and the position it was left with (`listMemory`, docs/features/admin-design/spec.md, „Powrót do listy”).
 */
const LIST = { list: true } as const;

type Check = Permission | ((staff: StaffMe | null) => boolean);

async function signedInStaff(): Promise<StaffMe | null> {
  // The permissions come from /me, which the layout loads only after the route resolves.
  const auth = useAuthStore();
  if (auth.staff === null) {
    await auth.load();
  }
  return auth.staff;
}

function allows(staff: StaffMe | null, check: Check): boolean {
  return typeof check === "function" ? check(staff) : can(staff, check);
}

/**
 * A screen for the staff with the permission (docs/features/staff-rbac/spec.md, „Panel”): the others land on the
 * dashboard with a message. When /me cannot be read the route is let through: the API checks the access and the view
 * shows the 403.
 */
function screenGuard(check: Check) {
  return async (_to: RouteLocationNormalized, from: RouteLocationNormalized) => {
    const staff = await signedInStaff();
    return staff === null || allows(staff, check) ? true : toDashboard(from, "denied");
  };
}

/**
 * Sends the staff member to the dashboard with a mark of the history entry it reads (`useAccessDenied`). From the
 * dashboard itself the router would drop the same target as a duplicate (with the state of the guard), so the guard marks
 * the current entry and stops the navigation; the dashboard reads the mark after it.
 */
function toDashboard(from: RouteLocationNormalized, mark: "denied" | "notFound") {
  if (from.name === "dashboard") {
    window.history.replaceState({ ...window.history.state, [mark]: true }, "");
    return false;
  }
  return { name: "dashboard", state: { [mark]: true } };
}

/** The form of a new object (or a change only some staff make): the others go back to the list it belongs to. */
function formGuard(check: Check, list: string) {
  return async () => (allows(await signedInStaff(), check) ? true : { name: list });
}

export function createAppRouter(userManager: SessionManager = getUserManager(), history: RouterHistory = createWebHistory()) {
  const router = createRouter({
    history,
    routes: [
      // The only route reachable without a user: it completes the sign-in.
      { path: "/auth/callback", name: "auth-callback", component: AuthCallbackView, meta: { public: true } },
      {
        path: "/",
        component: AppLayout,
        children: [
          { path: "", name: "dashboard", component: DashboardView },
          { path: "profile", name: "profile", component: ProfileView },
          { path: "notifications", name: "notifications", component: NotificationsView },
          {
            // One path for the list, the preview (read only) and the form of a product, so the menu stays on the list.
            path: "products",
            beforeEnter: screenGuard("catalog.products.view"),
            children: [
              { path: "", name: "products", component: ProductsView, meta: LIST },
              // Only the staff who may change products create one.
              { path: "new", name: "product-new", component: ProductFormView, beforeEnter: formGuard("catalog.products.manage", "products") },
              { path: ":id", name: "product", component: ProductDetailView },
              { path: ":id/edit", name: "product-edit", component: ProductFormView },
            ],
          },
          // The actions of the tree are hidden from the staff who may not change it; the API checks who changes it.
          { path: "categories", name: "categories", component: CategoriesView, meta: LIST, beforeEnter: screenGuard("catalog.products.view") },
          {
            // One path for the list and the pages, so the menu item of the promotions stays active on a promotion.
            path: "promotions",
            beforeEnter: screenGuard("marketing.promotions.manage"),
            children: [
              { path: "", name: "promotions", component: PromotionsView, meta: LIST },
              {
                path: "new",
                name: "promotion-new",
                component: PromotionFormView,
                beforeEnter: formGuard("marketing.promotions.manage", "promotions"),
              },
              { path: ":id", name: "promotion", component: PromotionFormView },
            ],
          },
          {
            // One path for the list and the pages, so the menu item of the discount codes stays active on a code.
            path: "discount-codes",
            beforeEnter: screenGuard("marketing.discount_codes.manage"),
            children: [
              { path: "", name: "discount-codes", component: DiscountCodesView, meta: LIST },
              {
                path: "new",
                name: "discount-code-new",
                component: DiscountCodeFormView,
                beforeEnter: formGuard("marketing.discount_codes.manage", "discount-codes"),
              },
              { path: ":id", name: "discount-code", component: DiscountCodeFormView },
            ],
          },
          // The views hide the actions from the staff who may not do them; the API checks who changes anything.
          { path: "filterable-parameters", name: "filterable-parameters", component: FilterableParametersView, meta: LIST, beforeEnter: screenGuard("catalog.products.view") },
          { path: "inventory", name: "inventory", component: InventoryView, meta: LIST, beforeEnter: screenGuard("inventory.stock.view") },
          { path: "warehouses", name: "warehouses", component: WarehousesView, meta: LIST, beforeEnter: screenGuard("inventory.stock.view") },
          {
            // One path for the list, the form and the detail, so the menu item of the transfers stays active on a transfer.
            path: "stock-transfers",
            beforeEnter: screenGuard("inventory.stock.view"),
            children: [
              { path: "", name: "stock-transfers", component: StockTransfersView, meta: LIST },
              {
                path: "new",
                name: "stock-transfer-new",
                component: StockTransferFormView,
                beforeEnter: formGuard("inventory.stock.change", "stock-transfers"),
              },
              { path: ":id", name: "stock-transfer", component: StockTransferDetailView },
            ],
          },
          {
            path: "system",
            name: "system",
            component: SystemView,
            beforeEnter: screenGuard("system.status.view"),
          },
          {
            path: "reports/sales",
            name: "reports-sales",
            component: ReportsSalesView,
            beforeEnter: screenGuard("reports.sales.view"),
          },
          {
            path: "exports",
            name: "exports",
            component: ExportsView,
            meta: LIST,
            // The staff who may export some grid.
            beforeEnter: screenGuard(canExportAny),
          },
          {
            path: "imports",
            name: "imports",
            component: ImportsView,
            meta: LIST,
            // The staff who may import some data.
            beforeEnter: screenGuard(canImportAny),
          },
          {
            // One path for the list and the detail, so the menu item of the orders stays active on a detail.
            path: "orders",
            beforeEnter: screenGuard("orders.view"),
            children: [
              { path: "", name: "orders", component: OrdersView, meta: LIST },
              { path: ":orderId", name: "order-detail", component: OrderDetailView },
              { path: ":orderId/edit", name: "order-details-edit", component: OrderDetailsFormView, beforeEnter: formGuard("orders.edit", "orders") },
            ],
          },
          {
            // One path for the list and the card, so the menu item of the requests stays active on a card.
            path: "return-requests",
            beforeEnter: screenGuard("returns.view"),
            children: [
              { path: "", name: "return-requests", component: ReturnRequestsView, meta: LIST },
              { path: ":requestId", name: "return-request", component: ReturnRequestDetailView },
            ],
          },
          {
            path: "reviews",
            name: "reviews",
            component: ReviewsView,
            meta: LIST,
            beforeEnter: screenGuard("catalog.reviews.moderate"),
          },
          {
            path: "audit-log",
            name: "audit-log",
            component: AuditLogView,
            meta: LIST,
            beforeEnter: screenGuard("system.audit.view"),
          },
          {
            path: "payment-refunds",
            name: "payment-refunds",
            component: PaymentRefundsView,
            meta: LIST,
            beforeEnter: screenGuard("finance.refunds.manage"),
          },
          {
            // One path for the list and the card, so the menu item of the invoices stays active on a card.
            path: "invoices",
            beforeEnter: screenGuard("finance.invoices.view"),
            children: [
              { path: "", name: "invoices", component: InvoicesView, meta: LIST },
              { path: ":invoiceId", name: "invoice", component: InvoiceDetailView },
            ],
          },
          {
            // One path for the list and the card, so the menu item of the customers stays active on a card.
            path: "customers",
            beforeEnter: screenGuard("customers.view"),
            children: [
              { path: "", name: "customers", component: CustomersView, meta: LIST },
              { path: ":customerId", name: "customer", component: CustomerDetailView, meta: LIST },
            ],
          },
          {
            // One path for the list and the form, so the menu item of the delivery stays active on a method.
            path: "delivery",
            // The list for the staff who see the methods; the form (it has no read-only state) for the ones who change them.
            beforeEnter: screenGuard("system.delivery_methods.view"),
            children: [
              { path: "", name: "delivery", component: DeliveryMethodsView, meta: LIST },
              { path: "new", name: "delivery-method-new", component: DeliveryMethodFormView, beforeEnter: formGuard("system.delivery_methods.manage", "delivery") },
              { path: ":id", name: "delivery-method", component: DeliveryMethodFormView, beforeEnter: formGuard("system.delivery_methods.manage", "delivery") },
            ],
          },
          {
            // The contents of the store: banners, sections of the home page, information pages.
            path: "content",
            beforeEnter: screenGuard("marketing.content.manage"),
            children: [
              { path: "banners", name: "content-banners", component: ContentBannersView, meta: LIST },
              { path: "banners/new", name: "content-banner-new", component: ContentBannerFormView },
              { path: "banners/:id", name: "content-banner", component: ContentBannerFormView },
              { path: "home-sections", name: "content-sections", component: ContentSectionsView, meta: LIST },
              { path: "home-sections/new", name: "content-section-new", component: ContentSectionFormView },
              { path: "home-sections/:id", name: "content-section", component: ContentSectionFormView },
              { path: "pages", name: "content-pages", component: ContentPagesView, meta: LIST },
              { path: "pages/:slug", name: "content-page", component: ContentPageFormView },
            ],
          },
          {
            path: "settings",
            name: "shop-settings",
            component: ShopSettingsView,
            beforeEnter: screenGuard("system.shop_settings.manage"),
          },
          {
            path: "staff",
            beforeEnter: screenGuard("staff.view"),
            children: [
              { path: "", name: "staff", component: StaffView, meta: LIST },
              { path: "new", name: "staff-new", component: StaffFormView, beforeEnter: formGuard("staff.accounts.manage", "staff") },
              { path: ":staffId", name: "staff-member", component: StaffMemberView },
            ],
          },
          {
            // One path for the cards, the details and the form of a role, so the menu item stays active on them.
            path: "roles",
            beforeEnter: screenGuard("staff.view"),
            children: [
              { path: "", name: "roles", component: RolesView },
              { path: "new", name: "role-new", component: RoleFormView, beforeEnter: formGuard("staff.roles.manage", "roles") },
              { path: ":roleId", name: "role", component: RoleDetailView, meta: LIST },
              { path: ":roleId/edit", name: "role-edit", component: RoleFormView, beforeEnter: formGuard("staff.roles.manage", "roles") },
            ],
          },
          {
            path: "settings/login",
            name: "login-settings",
            component: LoginSettingsView,
            beforeEnter: screenGuard("staff.login_policy.manage"),
          },
          // A guard, not `redirect`: a redirect is resolved before the login guard, which would then return to „/”
          // after signing in on a reload and lose the address the staff member asked for (and with it the mark).
          {
            path: ":pathMatch(.*)*",
            component: DashboardView,
            beforeEnter: (_to, from) => toDashboard(from, "notFound"),
          },
        ],
      },
    ],
  });

  // First: the guard of the memory of the lists marks every navigation, also the ones the next guard stops.
  installListMemory(router);

  router.beforeEach(async (to) => {
    if (to.meta.public === true) {
      return true;
    }
    try {
      const user = await userManager.getUser();
      if (user && !user.expired) {
        return true;
      }
      // After a reload the memory is empty; an active SSO session in Keycloak returns the user without a password.
      await userManager.signinRedirect({ state: { returnTo: to.fullPath } });
    } catch {
      // Keycloak unreachable: App.vue shows the problem with a retry action instead of a blank page.
      reportLoginProblem(LOGIN_SERVER_MESSAGE);
    }
    return false;
  });

  return router;
}
