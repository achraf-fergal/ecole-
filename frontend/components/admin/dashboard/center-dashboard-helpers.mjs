/**
 * Pure view-model helpers for the Center Admin Operational Dashboard.
 */
export const REPORTING_PERIODS=[{key:"7d",label:"Last 7 days"},{key:"30d",label:"Last 30 days"},{key:"90d",label:"Last 90 days"}];
export function buildDashboardKpiCards(centerSlug,kpis,periodLabel="Last 30 days",periodKey="30d"){
 const slug=encodeURIComponent(centerSlug||""),safe=kpis||{};
 return [
 {id:"new_leads_follow_up",label:"Leads Needing Follow-Up",value:Number(safe.new_leads_follow_up??0),scope:"snapshot",scopeLabel:"Current snapshot",hint:"New and follow-up admissions leads",href:"/admin/centers/"+slug+"/admissions?needs_follow_up=1"},
 {id:"active_students",label:"Active Students",value:Number(safe.active_students??0),scope:"snapshot",scopeLabel:"Current snapshot",hint:"Active profiles, accounts and center memberships",href:"/admin/centers/"+slug+"/students?status=active&eligible=1"},
 {id:"active_enrollments",label:"Active Enrollments",value:Number(safe.active_enrollments??0),scope:"snapshot",scopeLabel:"Current snapshot",hint:"Currently active enrollment records",href:"/admin/centers/"+slug+"/enrollments?active_at=1"},
 {id:"published_courses",label:"Published Courses",value:Number(safe.published_courses??0),scope:"snapshot",scopeLabel:"Current snapshot",hint:"Live courses in catalog",href:"/admin/centers/"+slug+"/courses?status=published"},
 {id:"certificates_issued_period",label:"Certificates Issued",value:Number(safe.certificates_issued_period??0),scope:"period",scopeLabel:periodLabel,hint:safe.certificates_total_valid!==undefined?Number(safe.certificates_total_valid)+" valid total":"Issued certificates ("+periodLabel+")",href:"/admin/centers/"+slug+"/certificates?status=issued&period="+encodeURIComponent(periodKey)}
 ];
}
export function buildNeedsAttentionItems(centerSlug,needsAttention,inactiveDays=14){
 const slug=encodeURIComponent(centerSlug||""),safe=needsAttention||{};
 return [
 {id:"leads_due",label:"Leads overdue or awaiting follow-up",count:Number(safe.leads_due_count??0),href:"/admin/centers/"+slug+"/admissions?follow_up_due=1",actionLabel:"Review due leads"},
 {id:"draft_courses",label:"Draft courses not yet published",count:Number(safe.draft_courses_count??0),href:"/admin/centers/"+slug+"/courses?status=draft",actionLabel:"Open drafts"},
 {id:"inactive_students",label:"Enrolled students inactive for "+inactiveDays+"+ days",count:Number(safe.inactive_students_count??0),href:"/admin/centers/"+slug+"/students?status=active&inactive_days="+encodeURIComponent(String(inactiveDays)),actionLabel:"View students"}
 ];
}
export function buildQuickActions(centerSlug,learningOverview=[]){
 const slug=encodeURIComponent(centerSlug||""),primary=learningOverview?.[0]?.slug,course=primary?encodeURIComponent(primary):null;
 return [
 {id:"create_course",label:"Create Course",href:"/admin/centers/"+slug+"/courses/new",primary:true},
 {id:"course_management",label:"Course Management",href:"/admin/centers/"+slug+"/courses",primary:false},
 {id:"student_directory",label:"Students",href:"/admin/centers/"+slug+"/students",primary:false},
 {id:"enrollments",label:"Enrollments",href:"/admin/centers/"+slug+"/enrollments",primary:false},
 {id:"assessment_management",label:"Assessments",href:course?"/admin/centers/"+slug+"/courses/"+course+"?section=assessments":"/admin/centers/"+slug+"/courses",primary:false},
 {id:"certificate_records",label:"Certificates",href:"/admin/centers/"+slug+"/certificates",primary:false},
 {id:"review_leads",label:"Admissions Inbox",href:"/admin/centers/"+slug+"/admissions",primary:false}
 ];
}
export function isCenterDashboardEmpty(data){
 if(!data)return true;const k=data.kpis||{};
 const total=Number(k.new_leads_follow_up??0)+Number(k.active_students??0)+Number(k.active_enrollments??0)+Number(k.published_courses??0)+Number(k.certificates_issued_period??0);
 return total===0&&(!data.learning_overview||data.learning_overview.length===0)&&(!data.recent_activity||data.recent_activity.length===0);
}


export function buildCourseEnrollmentHref(centerSlug, courseId) {
  return `/admin/centers/${encodeURIComponent(centerSlug || "")}/enrollments?active_at=1&course_id=${encodeURIComponent(String(courseId))}`;
}

export function buildCourseEnrollmentHref(centerSlug, courseId) {
  return `/admin/centers/${encodeURIComponent(centerSlug || "")}/enrollments?active_at=1&course_id=${encodeURIComponent(String(courseId))}`;
}
