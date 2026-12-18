import type { ReactNode } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useNavigate } from "@tanstack/react-router";
import { toast } from "sonner";
import { PeopleAdmin, type PersonInput } from "@/components/admin/PeopleAdmin";
import {
  createPerson,
  deletePerson,
  fetchPeople,
  impersonateUser,
  resetPersonUsage,
  updatePerson,
} from "@/lib/admin-api";
import { errorMessage } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { dashboardRouteForUser } from "@/lib/auth-routes";
import { fill, useAppT } from "@/lib/i18n-app";

type Role = "student" | "mentor" | "admin";

/** Data-connected wrapper around the shared people table. */
export function PeopleAdminLive({
  title,
  role,
  addLabel,
  above,
}: {
  title: string;
  role: Role;
  addLabel: string;
  above?: ReactNode;
}) {
  const qc = useQueryClient();
  const auth = useAuth();
  const navigate = useNavigate();
  const { t } = useAppT();
  const tp = t.adminPeople;
  const key = ["admin", "people", role];

  const { data, isLoading, error } = useQuery({ queryKey: key, queryFn: () => fetchPeople(role) });

  const invalidate = () => qc.invalidateQueries({ queryKey: key });

  const create = useMutation({
    mutationFn: (values: PersonInput) =>
      createPerson({
        name: values.name,
        email: values.email,
        phone: values.phone,
        country: values.country,
        role,
      }),
    onSuccess: () => {
      toast.success(tp.created);
      invalidate();
    },
    onError: (e) => toast.error(errorMessage(e, tp.createError)),
  });

  const update = useMutation({
    mutationFn: ({ id, values }: { id: string; values: PersonInput }) =>
      updatePerson(id, {
        name: values.name,
        email: values.email,
        phone: values.phone,
        status: values.status,
        plan_code: values.plan_code,
        ...(values.status === "suspended"
          ? {
              suspension_reason: values.suspension_reason?.trim() || null,
              suspended_until: values.suspended_until ? `${values.suspended_until}T23:59:59` : null,
            }
          : {}),
      }),
    onSuccess: () => {
      toast.success(tp.saved);
      invalidate();
    },
    onError: (e) => toast.error(errorMessage(e, tp.saveError)),
  });

  const remove = useMutation({
    mutationFn: (id: string) => deletePerson(id),
    onSuccess: () => {
      toast.success(tp.deleted);
      invalidate();
    },
    onError: (e) => toast.error(errorMessage(e, tp.deleteError)),
  });

  const impersonate = useMutation({
    mutationFn: ({ id, reason }: { id: string; reason: string }) => impersonateUser(id, reason),
    onSuccess: async (result) => {
      // Swap the whole session over to the minted token, then land on the
      // dashboard that user would normally see.
      const me = await auth.adoptSession(result.token);
      toast.success(fill(tp.impersonateSuccess, { name: result.user.name }));
      navigate({ to: dashboardRouteForUser(me.user) });
    },
    onError: (e) => toast.error(errorMessage(e, tp.impersonateError)),
  });

  const resetUsage = useMutation({
    mutationFn: (id: string) => resetPersonUsage(id),
    onSuccess: (person) => {
      toast.success(fill(tp.resetSuccess, { name: person.name }));
      invalidate();
    },
    onError: (e) => toast.error(errorMessage(e, tp.resetError)),
  });

  if (error) toast.error(errorMessage(error, tp.loadError), { id: `people-${role}` });

  return (
    <PeopleAdmin
      above={above}
      title={title}
      data={data ?? []}
      variant={role}
      addLabel={addLabel}
      loading={isLoading}
      onCreate={(values) => create.mutate(values)}
      onUpdate={(id, values) => update.mutate({ id, values })}
      onDelete={(person) => remove.mutate(person.id)}
      onResetUsage={(person) => resetUsage.mutate(person.id)}
      onImpersonate={(person, reason) => impersonate.mutate({ id: person.id, reason })}
    />
  );
}
