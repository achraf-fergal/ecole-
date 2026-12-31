import test from "node:test";
import assert from "node:assert/strict";
import {buildCourseEnrollmentHref,buildDashboardKpiCards,buildNeedsAttentionItems,buildQuickActions,isCenterDashboardEmpty} from "../components/admin/dashboard/center-dashboard-helpers.mjs";
import {buildAdmissionsQuery} from "../components/admin/admissions/admissions-helpers.mjs";
import {COURSE_WORKSPACE_SECTIONS,getFinalExamPolicyMeta,resolveCourseWorkspaceSection} from "../components/admin/course-details/course-workspace-sections.mjs";
test("dashboard KPI drilldowns preserve each metric exact scope",()=>{
 const cards=buildDashboardKpiCards("atlas-center",{new_leads_follow_up:4,active_students:19,active_enrollments:23,published_courses:5,certificates_issued_period:3,certificates_total_valid:11},"Last 7 days","7d");
 assert.equal(cards.length,5);
 assert.deepEqual(cards.map(c=>[c.id,c.value,c.scope,c.href]),[
 ["new_leads_follow_up",4,"snapshot","/admin/centers/atlas-center/admissions?needs_follow_up=1"],
 ["active_students",19,"snapshot","/admin/centers/atlas-center/students?status=active&eligible=1"],
 ["active_enrollments",23,"snapshot","/admin/centers/atlas-center/enrollments?active_at=1"],
 ["published_courses",5,"snapshot","/admin/centers/atlas-center/courses?status=published"],
 ["certificates_issued_period",3,"period","/admin/centers/atlas-center/certificates?status=issued&period=7d"]]);
 assert.match(cards[4].hint,/11 valid total/);
});
test("needs-attention drilldowns match due leads, draft courses and inactive enrolled students",()=>{
 const items=buildNeedsAttentionItems("atlas-center",{leads_due_count:2,draft_courses_count:1,inactive_students_count:3},14);
 assert.equal(items[0].href,"/admin/centers/atlas-center/admissions?follow_up_due=1");
 assert.equal(items[1].href,"/admin/centers/atlas-center/courses?status=draft");
 assert.equal(items[2].href,"/admin/centers/atlas-center/students?status=active&inactive_days=14");
 assert.match(items[2].label,/14\+ days/);
});
test("quick actions expose center-wide enrollment and certificate directories",()=>{
 const actions=buildQuickActions("atlas-center",[{id:10,slug:"english-b2"}]);assert.equal(actions.length,7);
 assert.equal(actions[3].href,"/admin/centers/atlas-center/enrollments");assert.equal(actions[5].href,"/admin/centers/atlas-center/certificates");
});
test("admissions drilldown requests new and follow-up statuses",()=>{
 const q=buildAdmissionsQuery({needsFollowUp:true,page:1,perPage:15});assert.equal(q.get("needs_follow_up"),"1");assert.equal(q.get("page"),"1");assert.equal(q.get("per_page"),"15");
});
test("dashboard empty state and course workspace metadata remain stable",()=>{
 assert.equal(isCenterDashboardEmpty(null),true);
 assert.equal(isCenterDashboardEmpty({kpis:{new_leads_follow_up:0,active_students:0,active_enrollments:0,published_courses:0,certificates_issued_period:0},learning_overview:[],recent_activity:[]}),true);
 assert.equal(isCenterDashboardEmpty({kpis:{new_leads_follow_up:1,active_students:0,active_enrollments:0,published_courses:0,certificates_issued_period:0},learning_overview:[],recent_activity:[]}),false);
 assert.deepEqual(COURSE_WORKSPACE_SECTIONS.map(s=>s.id),["overview","curriculum","assessments","final-exam","learners","certificates","settings"]);
 assert.equal(resolveCourseWorkspaceSection("certificates"),"certificates");assert.equal(resolveCourseWorkspaceSection("invalid-section"),"overview");
 assert.equal(getFinalExamPolicyMeta("required").key,"required");assert.equal(getFinalExamPolicyMeta("optional").key,"optional");assert.equal(getFinalExamPolicyMeta(null).key,"none");
});

test("per-course enrollment drilldown uses the exact course and center filter", () => {
  assert.equal(
    buildCourseEnrollmentHref("atlas center", 42),
    "/admin/centers/atlas%20center/enrollments?active_at=1&course_id=42"
  );
});
