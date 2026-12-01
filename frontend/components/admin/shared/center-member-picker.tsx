"use client";

import { useEffect, useState } from "react";
import { apiGetCenterUsers, type CenterMember } from "@/lib/admin";

export default function CenterMemberPicker({ centerSlug, role, selectedId, onSelect, label = "Center member" }: {
  centerSlug: string; role?: string; selectedId: number | null; onSelect: (member: CenterMember | null) => void; label?: string;
}) {
  const [search, setSearch] = useState("");
  const [members, setMembers] = useState<CenterMember[]>([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");

  useEffect(() => {
    let active = true;
    const timer = window.setTimeout(() => {
      setLoading(true);
      void apiGetCenterUsers(centerSlug, { search, role, activeOnly: true, page: 1 })
        .then((page) => { if (active) { setMembers(page.data); setError(""); } })
        .catch((cause: unknown) => { if (active) setError(cause instanceof Error ? cause.message : "Could not search center members."); })
        .finally(() => { if (active) setLoading(false); });
    }, 250);
    return () => { active = false; window.clearTimeout(timer); };
  }, [centerSlug, role, search]);

  return <label className="block text-xs font-bold text-slate-700">{label}
    <input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search name or email" className="mt-1 min-h-10 w-full rounded-lg border border-slate-200 px-3 text-sm font-normal" />
    <select value={selectedId ?? ""} onChange={(event) => onSelect(members.find((member) => member.id === Number(event.target.value)) ?? null)} className="mt-2 min-h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm font-normal">
      <option value="">Choose a member</option>{members.map((member) => <option key={member.id} value={member.id}>{member.name} · {member.email}</option>)}
    </select>
    {loading && <span className="mt-1 block font-normal text-slate-500">Searching…</span>}{error && <span role="alert" className="mt-1 block font-normal text-red-700">{error}</span>}
  </label>;
}
