import type { AuthUser, UserCenterMembership } from "@/lib/auth";

export interface DashboardNavModel {
  activeCenter: UserCenterMembership | null;
  showMyLearning: boolean;
  showTeachingCourses: boolean;
  teachingCoursesHref: string | null;
  showCenterAdminTools: boolean;
  showAdmissions: boolean;
  admissionsHref: string | null;
  showStudents: boolean;
  studentsHref: string | null;
  showManageCourses: boolean;
  manageCoursesHref: string | null;
  showPlatformAdminNav: boolean;
  platformAdminLabel: string;
  platformAdminHref: string;
}

export function hasCenterRole(
  center: UserCenterMembership | null | undefined,
  roleKey: string
): boolean;

export function resolveActiveCenter(
  user: AuthUser | null | undefined,
  activeCenterSlug?: string
): UserCenterMembership | null;

export function resolveInitialAdminCenterSlug(
  user: AuthUser | null | undefined
): string;

export function resolveDashboardNavModel(
  user: AuthUser | null | undefined,
  activeCenterSlug?: string
): DashboardNavModel;
