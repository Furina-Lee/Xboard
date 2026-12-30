import { useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { BellRing, History, ListChecks, Search } from 'lucide-react';
import { api } from '../../lib/api';
import { useAsync } from '../../lib/hooks';
import type { User } from '../../lib/types';
import { DataTable, Pagination, type Column } from '../../components/DataTable';
import { Drawer } from '../../components/feedback';
import { Avatar, Badge, Button, Card, Empty, Input, PageHeader, Select, Spinner } from '../../components/ui';
import { BatchUpdateModal } from './BatchUpdateModal';
import { ReminderModal, type ReminderSettings } from './ReminderModal';
import { UserTimeline } from './UserTimeline';
import { ExpireCell, TrafficCell } from './cells';

type Row = Pick<User, 'id' | 'email' | 'plan' | 'banned' | 'is_admin' | 'is_staff' | 'expired_at' | 'u' | 'd' | 'transfer_enable'>;
interface Result {
  items: Row[];
  total: number;
  plans: { id: number; name: string }[];
  reminders: ReminderSettings;
}
type Scope = 'selected' | 'filtered' | 'all';
const canSelect = (u: Row) => !u.is_admin && !u.is_staff;
const pageSize = 30;

export default function UserOperationsPage() {
  const [params, setParams] = useSearchParams();
  // Changing the applied query clears the previous page's selection and confirmation.
  return <Operations key={params.toString()} params={params} apply={(next) => setParams(next, { replace: true })} />;
}

function Operations({ params, apply }: { params: URLSearchParams; apply: (next: Record<string, string>) => void }) {
  const id = params.get('id') || '';
  const page = Math.max(1, Number.parseInt(params.get('page') || '', 10) || 1);
  const filters = {
    q: id || params.get('q') || '',
    plan: params.get('plan') || '',
    state: params.get('state') || '',
    expires: params.get('expires') || '',
  };
  const [draft, setDraft] = useState(filters);
  const [selected, setSelected] = useState<Set<string | number>>(new Set());
  const [scope, setScope] = useState<Scope>('selected');
  const [timeline, setTimeline] = useState(Number(id) || 0);
  const [modal, setModal] = useState<'batch' | 'reminders' | null>(null);
  const query = Object.fromEntries(Object.entries(filters).filter(([, value]) => value));
  const changed = filters.q !== draft.q || filters.state !== draft.state || filters.plan !== draft.plan || filters.expires !== draft.expires;
  const filtered = Object.keys(query).length > 0;
  const { data, loading, error, reload } = useAsync(
    (signal) => api.get<{ data: Result }>('/user/operations', { params: { ...query, page }, signal }).then((r) => r.data), [],
  );

  const rows = data?.items ?? [];
  const person = rows.find((u) => u.id === timeline);
  const columns: Column<Row>[] = [
    {
      key: 'user', title: '用户', primary: true,
      render: (u) => (
        <div className="cell-user">
          <Avatar text={u.email} size={34} />
          <div className="stack" style={{ gap: 3, minWidth: 0 }}>
            <Link className="cell-main ellipsis ops-email" title={u.email} to={`/users?q=${encodeURIComponent(u.email)}`}>{u.email}</Link>
            <span className="cell-sub">#{u.id}
              {!!u.is_admin && <Badge tone="accent">管理员</Badge>}
              {!!u.is_staff && <Badge tone="info">员工</Badge>}
              {!!u.banned && <Badge tone="danger">封禁</Badge>}
            </span>
          </div>
        </div>
      ),
    },
    { key: 'plan', title: '套餐', render: u => u.plan?.name || <span className="muted">无订阅</span> },
    { key: 'traffic', title: '用量 / 额度', render: u => <TrafficCell u={u} /> },
    { key: 'expiry', title: '到期时间', render: u => <ExpireCell ts={u.expired_at} /> },
    {
      key: 'timeline', title: '', align: 'right', sticky: true,
      render: u => <Button size="sm" icon={<History size={15} />} onClick={() => setTimeline(u.id)}>时间线</Button>,
    },
  ];

  if (error) {
    return <Card><Empty title="用户列表加载失败" description={error instanceof Error ? error.message : undefined}
      action={<Button onClick={reload}>重新加载</Button>} /></Card>;
  }
  if (!data) return <Spinner />;

  const scopeText = {
    selected: `选中的 ${selected.size} 个用户`,
    filtered: `全部筛选结果（共 ${data.total} 人）`,
    all: '全站普通用户',
  };
  const body = scope === 'selected' ? { scope, user_ids: Array.from(selected, Number) }
    : scope === 'filtered' ? { scope, ...query } : { scope };
  const canBatch = !loading && !changed && (scope === 'selected' ? selected.size > 0
    : scope === 'filtered' ? filtered && data.total > 0 : true);

  return (
    <>
      <PageHeader title="用户时间线与批量管理"
        description="点击用户查看时间线，勾选后可批量调整订阅、流量和账号状态。"
        actions={<Button icon={<BellRing size={16} />} onClick={() => setModal('reminders')} disabled={loading}>
          到期提醒{data.reminders.enabled && <Badge tone="success">已开启</Badge>}
        </Button>}
      />
      <Card padded={false}>
        <form className="toolbar ops-filters" onSubmit={(e) => {
          e.preventDefault();
          apply(Object.fromEntries(Object.entries({ ...draft, q: draft.q.trim() }).filter(([, v]) => v)));
        }}>
          <div className="search">
            <Search size={15} />
            <Input aria-label="邮箱或用户 ID" placeholder="邮箱或用户 ID" value={draft.q} maxLength={128}
              onChange={e => setDraft({ ...draft, q: e.target.value })} />
          </div>
          <Select aria-label="套餐" value={draft.plan} onChange={e => setDraft({ ...draft, plan: e.target.value })}>
            <option value="">全部套餐</option>
            {data.plans.map(plan => <option key={plan.id} value={plan.id}>{plan.name}</option>)}
          </Select>
          <Select aria-label="用户状态" value={draft.state} onChange={e => setDraft({ ...draft, state: e.target.value })}>
            <option value="">全部状态</option>
            <option value="active">有效</option>
            <option value="expired">已过期</option>
            <option value="banned">已封禁</option>
          </Select>
          <Input type="date" aria-label="即将到期日" placeholder="即将到期日" value={draft.expires}
            onChange={e => setDraft({ ...draft, expires: e.target.value })} />
          <Button type="submit">筛选</Button>
          <Button variant="ghost" disabled={!filtered && !changed} onClick={() => {
            setDraft({ q: '', plan: '', state: '', expires: '' });
            apply({});
          }}>清空</Button>
        </form>
        <div className="toolbar ops-actions">
          <div className="small muted" aria-live="polite">
            {changed ? '请先应用筛选条件' : <>共 {data.total} 人 · 已选 <b>{selected.size}</b> 人 · 批量操作排除管理员和员工</>}
          </div>
          <span className="toolbar-spacer" />
          <Select aria-label="操作范围" value={scope} onChange={e => setScope(e.target.value as Scope)}>
            <option value="selected">选中用户</option>
            <option value="filtered" disabled={!filtered}>全部筛选结果</option>
            <option value="all">全部普通用户</option>
          </Select>
          <Button variant="primary" disabled={!canBatch} icon={<ListChecks size={16} />} onClick={() => setModal('batch')}>批量管理</Button>
        </div>
        <DataTable columns={columns} rows={rows} rowKey={u => u.id} loading={loading}
          selectable isRowSelectable={canSelect} selected={selected} onSelectedChange={(next) => { setSelected(next); setScope('selected'); }} onRowClick={u => setTimeline(u.id)}
          empty={<Empty title="没有匹配的用户" description="请更换筛选条件后重试。" />}
        />
        <Pagination page={page} pageSize={pageSize} pageSizes={[pageSize]} total={data.total}
          onChange={n => apply({ ...query, page: String(n) })} />
      </Card>
      {person && <Drawer open title="用户时间线" subtitle={`#${person.id} · ${person.email}`} onClose={() => {
        setTimeline(0);
        if (id) apply(query);
      }}>
        <UserTimeline userId={person.id} key={person.id} />
      </Drawer>}
      {modal === 'batch' && <BatchUpdateModal scopeText={scopeText[scope]} body={body} planQuery={{ plans: data.plans, loading, error, reload }}
        onClose={() => setModal(null)}
        onDone={() => { setModal(null); setScope('selected'); setSelected(new Set()); reload(); }}
      />}
      {modal === 'reminders' && <ReminderModal settings={data.reminders} onClose={() => setModal(null)}
        onSaved={() => { setModal(null); reload(); }}
      />}
    </>
  );
}
