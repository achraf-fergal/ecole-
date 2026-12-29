import type { AuthUser, UserCenterMembership } from "@/lib/auth";

export interface DashboardNavOptions {
  singleCenterMode?: boolean;
}

export interface DashboardNavModel {
  activeCenter: UserCenterMembership | null;
  singleCenterMode: boolean;
  showCenterSwitcher: boolean;
  showMyLearning: boolean;
  showTeachingCourses: boolean;
  teachingCoursesHref: string | null;
  showCenterAdminTools: boolean;
  showDashboard: boolean;
  dashboardHref: string | null;
  showAdmissions: boolean;
  admissionsHref: string | null;
  showStudents: boolean;
  studentsHref: string | null;
  showTeachers: boolean;
  teachersHref: string | null;
  showEnrollments: boolean;
  enrollmentsHref: string | null;
  showPayments: boolean;
  showCertificates: boolean;
  certificatesHref: string | null;
  timetableHref: string;
  trainingAssignmentsHref: string;
  showManageCourses: boolean;
  manageCoursesHref: string | null;
  showAssistant: boolean;
  assistantHref: string | null;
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
  activeCenterSlug?: string,
  options?: DashboardNavOptions
): DashboardNavModel;
