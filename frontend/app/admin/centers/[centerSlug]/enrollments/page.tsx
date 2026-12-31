import {Suspense} from "react";import {notFound} from "next/navigation";import CenterEnrollmentsClient from "@/components/admin/enrollments/center-enrollments-client";
interface PageProps{params:Promise<{centerSlug:string}>}
async function Route({params}:PageProps){const {centerSlug}=await params;if(!/^[\w-]{1,150}$/.test(centerSlug))notFound();return <CenterEnrollmentsClient key={centerSlug} centerSlug={centerSlug}/>;}
export default function Page(props:PageProps){return <Suspense fallback={<div className="p-10 text-center">Loading enrollments…</div>}><Route {...props}/></Suspense>;}
