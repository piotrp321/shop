import type { UserManager } from "oidc-client-ts";
import { createRouter, createWebHistory, type RouterHistory } from "vue-router";
import { LOGIN_SERVER_MESSAGE, reportLoginProblem } from "@/auth/loginProblem";
import { getUserManager } from "@/auth/userManager";
import { installListMemory } from "@/composables/listMemory";
import { canChangeStock, canCompleteRefunds, canManageContent, canManageDelivery, canManageDiscountCodes, canManageInvoices, canManageProducts, canManagePromotions, canManageShopSettings, canManageStaffSecurity, canModerateReviews, canViewCustomers, canViewOrders, canViewSales, canViewSystem } from "@/auth/permissions";
import { canExportAny } from "@/csv/csvExport";
import { canImportAny } from "@/csv/csvImport";
import AppLayout from "@/layout/AppLayout.vue";
import { useAuthStore } from "@/stores/auth";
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
import OrdersView from "@/views/OrdersView.vue";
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
import StaffView from "@/views/StaffView.vue";
import ReportsSalesView from "@/views/ReportsSalesView.vue";
import SystemView from "@/views/SystemView.vue";
import WarehousesView from "@/views/WarehousesView.vue";
import FilterableParametersView from "@/views/FilterableParametersView.vue";

type SessionManager = Pick<UserManager, "getUser" | "signinRedirect">;

/**
 * A screen of a list (and the card of a customer, with the list of its orders): a return to it shows the page, the
 * parameters and the position it was left with (`listMemory`, docs/features/admin-design/spec.md, „Powrót do listy”).
 */
const LIST = { list: true } as const;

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
          { path: "products", name: "products", component: ProductsView, meta: LIST },
          {
            path: "products/new",
            name: "product-new",
            component: ProductFormView,
            // Only the staff who may change products create one; the roles come from /me, which the layout loads only after the route resolves.
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return canManageProducts(auth.staff) ? true : { name: "products" };
            },
          },
          // The preview (read only) and the form of a saved product; both are on the path of the list, so the menu stays on it.
          { path: "products/:id", name: "product", component: ProductDetailView },
          { path: "products/:id/edit", name: "product-edit", component: ProductFormView },
          // Every staff member with a role reads the tree; the actions are hidden for the others and the API checks who changes it.
          { path: "categories", name: "categories", component: CategoriesView, meta: LIST },
          {
            // One path for the list and the pages, so the menu item of the promotions stays active on a promotion.
            path: "promotions",
            // Only admin and marketing open the promotions; the others land on the dashboard with a message. When /me cannot be
            // read the route is let through: the API checks the access and the view shows the 403.
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canManagePromotions(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
            children: [
              { path: "", name: "promotions", component: PromotionsView, meta: LIST },
              {
                path: "new",
                name: "promotion-new",
                component: PromotionFormView,
                // Only the staff who may change promotions create one; the roles come from /me, as for a new product.
                beforeEnter: async () => {
                  const auth = useAuthStore();
                  if (auth.staff === null) {
                    await auth.load();
                  }
                  return canManagePromotions(auth.staff) ? true : { name: "promotions" };
                },
              },
              { path: ":id", name: "promotion", component: PromotionFormView },
            ],
          },
          {
            // One path for the list and the pages, so the menu item of the discount codes stays active on a code.
            path: "discount-codes",
            // Only admin and marketing open the discount codes; the others land on the dashboard with a message. When /me cannot be
            // read the route is let through: the API checks the access and the view shows the 403.
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canManageDiscountCodes(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
            children: [
              { path: "", name: "discount-codes", component: DiscountCodesView, meta: LIST },
              {
                path: "new",
                name: "discount-code-new",
                component: DiscountCodeFormView,
                // Only the staff who may change discount codes create one; the roles come from /me, as for a new product.
                beforeEnter: async () => {
                  const auth = useAuthStore();
                  if (auth.staff === null) {
                    await auth.load();
                  }
                  return canManageDiscountCodes(auth.staff) ? true : { name: "discount-codes" };
                },
              },
              { path: ":id", name: "discount-code", component: DiscountCodeFormView },
            ],
          },
          // Every staff member with a role reads the list; the actions are hidden for the others and the API checks who changes it.
          { path: "filterable-parameters", name: "filterable-parameters", component: FilterableParametersView, meta: LIST },
          { path: "inventory", name: "inventory", component: InventoryView, meta: LIST },
          // Every staff member with a role reads the warehouses; the actions are hidden for the others and the API checks who changes them.
          { path: "warehouses", name: "warehouses", component: WarehousesView, meta: LIST },
          {
            // One path for the list, the form and the detail, so the menu item of the transfers stays active on a transfer.
            // Every staff member reads the transfers; creating and changing them is for admin and warehouse (the API checks it).
            path: "stock-transfers",
            children: [
              { path: "", name: "stock-transfers", component: StockTransfersView, meta: LIST },
              {
                path: "new",
                name: "stock-transfer-new",
                component: StockTransferFormView,
                // Only the staff who may change stock create one; the roles come from /me, as for a new product.
                beforeEnter: async () => {
                  const auth = useAuthStore();
                  if (auth.staff === null) {
                    await auth.load();
                  }
                  return canChangeStock(auth.staff) ? true : { name: "stock-transfers" };
                },
              },
              { path: ":id", name: "stock-transfer", component: StockTransferDetailView },
            ],
          },
          {
            path: "system",
            name: "system",
            component: SystemView,
            // Only the administrators open it; the others land on the dashboard with a message. When /me cannot be read the
            // route is let through: the API gives no system data to the others and the view says so.
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canViewSystem(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
          },
          {
            path: "reports/sales",
            name: "reports-sales",
            component: ReportsSalesView,
            // Only the administrators open it (the API refuses the others); the rest land on the dashboard with a message.
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canViewSales(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
          },
          {
            path: "exports",
            name: "exports",
            component: ExportsView,
            meta: LIST,
            // The staff who may export some grid; the others land on the dashboard with a message. When /me cannot be read
            // the route is let through: the API checks the access and the view shows the 403.
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canExportAny(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
          },
          {
            path: "imports",
            name: "imports",
            component: ImportsView,
            meta: LIST,
            // The staff who may import some data; the others land on the dashboard with a message (as „Eksporty”).
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canImportAny(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
          },
          {
            // One path for the list and the detail, so the menu item of the orders stays active on a detail.
            path: "orders",
            // Only the staff with access to the orders open them; the others land on the dashboard with a message. When
            // /me cannot be read the route is let through: the API checks the access and the view shows the 403.
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canViewOrders(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
            children: [
              { path: "", name: "orders", component: OrdersView, meta: LIST },
              { path: ":orderId", name: "order-detail", component: OrderDetailView },
            ],
          },
          {
            // One path for the list and the card, so the menu item of the requests stays active on a card.
            path: "return-requests",
            // The staff who see the orders see their requests; the others land on the dashboard with a message. When /me
            // cannot be read the route is let through: the API checks the access and the view shows the 403.
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canViewOrders(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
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
            // Only admin and marketing moderate the reviews; the others land on the dashboard with a message. When /me
            // cannot be read the route is let through: the API checks the access and the view shows the 403.
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canModerateReviews(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
          },
          {
            path: "payment-refunds",
            name: "payment-refunds",
            component: PaymentRefundsView,
            meta: LIST,
            // Only admin and support complete the refunds of payments; the others land on the dashboard with a message. When
            // /me cannot be read the route is let through: the API checks the access and the view shows the 403.
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canCompleteRefunds(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
          },
          {
            // One path for the list and the card, so the menu item of the invoices stays active on a card.
            path: "invoices",
            // Only admin and support open the invoices; the others land on the dashboard with a message. When /me cannot
            // be read the route is let through: the API checks the access and the view shows the 403.
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canManageInvoices(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
            children: [
              { path: "", name: "invoices", component: InvoicesView, meta: LIST },
              { path: ":invoiceId", name: "invoice", component: InvoiceDetailView },
            ],
          },
          {
            // One path for the list and the card, so the menu item of the customers stays active on a card.
            path: "customers",
            // Only admin and support open the customers; the others land on the dashboard with a message. When /me cannot
            // be read the route is let through: the API checks the access and the view shows the 403.
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canViewCustomers(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
            children: [
              { path: "", name: "customers", component: CustomersView, meta: LIST },
              { path: ":customerId", name: "customer", component: CustomerDetailView, meta: LIST },
            ],
          },
          {
            // One path for the list and the form, so the menu item of the delivery stays active on a method.
            path: "delivery",
            // Only the administrators open the delivery methods; the others land on the dashboard with a message. When /me
            // cannot be read the route is let through: the API checks the access and the view shows the 403.
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canManageDelivery(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
            children: [
              { path: "", name: "delivery", component: DeliveryMethodsView, meta: LIST },
              { path: "new", name: "delivery-method-new", component: DeliveryMethodFormView },
              { path: ":id", name: "delivery-method", component: DeliveryMethodFormView },
            ],
          },
          {
            // The contents of the store (banners, sections of the home page, information pages): admin and marketing; the
            // others land on the dashboard with a message. When /me cannot be read the route is let through: the API checks.
            path: "content",
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canManageContent(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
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
            // Only the administrators open the settings of the shop; the others land on the dashboard with a message.
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canManageShopSettings(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
          },
          {
            path: "staff",
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canManageStaffSecurity(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
            children: [
              { path: "", name: "staff", component: StaffView, meta: LIST },
              { path: ":staffId", name: "staff-member", component: StaffMemberView },
            ],
          },
          {
            path: "settings/login",
            name: "login-settings",
            component: LoginSettingsView,
            beforeEnter: async () => {
              const auth = useAuthStore();
              if (auth.staff === null) {
                await auth.load();
              }
              return auth.staff === null || canManageStaffSecurity(auth.staff) ? true : { name: "dashboard", state: { denied: true } };
            },
          },
          { path: ":pathMatch(.*)*", redirect: "/" },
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
