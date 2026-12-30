import { api } from './api';
import { useAsync } from './hooks';
import type { Plan, ServerGroup } from './types';

// 套餐和权限组在多个页面用到，页面内存缓存一份，避免反复请求

let plansPromise: Promise<Plan[]> | null = null;
let groupsPromise: Promise<ServerGroup[]> | null = null;
const noPlans: Plan[] = [];
const noGroups: ServerGroup[] = [];

export function loadPlans(force = false): Promise<Plan[]> {
  if (!plansPromise || force) {
    const pending: Promise<Plan[]> = api.get<{ data: Plan[] }>('/plan/fetch').then((r) => r.data ?? []).catch((e) => {
      if (plansPromise === pending) plansPromise = null;
      throw e;
    });
    plansPromise = pending;
  }
  return plansPromise;
}

export function loadGroups(force = false): Promise<ServerGroup[]> {
  if (!groupsPromise || force) {
    const pending: Promise<ServerGroup[]> = api.get<{ data: ServerGroup[] }>('/server/group/fetch').then((r) => r.data ?? []).catch((e) => {
      if (groupsPromise === pending) groupsPromise = null;
      throw e;
    });
    groupsPromise = pending;
  }
  return groupsPromise;
}

export function usePlanCatalog(refresh = false) {
  const result = useAsync(() => loadPlans(refresh), [refresh]);
  return { ...result, plans: result.data ?? noPlans };
}

export type PlanCatalog = Pick<ReturnType<typeof usePlanCatalog>, 'loading' | 'error' | 'reload'> & {
  plans: Pick<Plan, 'id' | 'name'>[];
};

export function useGroupCatalog() {
  const result = useAsync(() => loadGroups(), []);
  return { ...result, groups: result.data ?? noGroups };
}

export function usePlans(): Plan[] {
  return usePlanCatalog().plans;
}

export type OptionQuery<T> = {
  data: T[] | null;
  loading: boolean;
  error: unknown;
  reload: () => void;
};
