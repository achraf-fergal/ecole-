import PlacementTestDirectory from "@/components/admin/placement-tests/placement-test-directory";
export default async function Page({params}:{params:Promise<{centerSlug:string}>}){const {centerSlug}=await params;return <PlacementTestDirectory centerSlug={centerSlug}/>;}
