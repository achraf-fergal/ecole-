import PlacementTestDirectory from "@/components/admin/placement-tests/placement-test-directory";
export default async function Page({params}:{params:Promise<{centerSlug:string;studentId:string}>}){const {centerSlug,studentId}=await params;return <PlacementTestDirectory centerSlug={centerSlug} studentId={Number(studentId)}/>;}
