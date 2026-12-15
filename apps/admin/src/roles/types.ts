import type { components } from "@/api/schema";

/** The shapes of the role and access endpoints (docs/features/staff-rbac/spec.md, „Kontrakt API”). */
export type PermissionGroup = components["schemas"]["PermissionGroupResponse"];
export type RoleView = components["schemas"]["RoleResponse"];
export type RoleMember = components["schemas"]["RoleMemberResponse"];
export type StaffAccess = components["schemas"]["StaffAccessResponse"];
export type EffectivePermission = StaffAccess["effective"][number];
export type PermissionSource = EffectivePermission["sources"][number];
export type AccessChange = components["schemas"]["AccessChangeResponse"];
