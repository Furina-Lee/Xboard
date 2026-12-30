import { useMemo, useState } from 'react';
import { ArrowDown, ArrowUp, ArrowUpDown, Boxes, Pencil, Plus, Search, Trash2 } from 'lucide-react';
import { api } from '../../lib/api';
import { useAsync } from '../../lib/hooks';
import { loadPlans } from '../../lib/catalog';
import { RESET_METHODS, type Plan } from '../../lib/types';
import { DataTable, type Column } from '../../components/DataTable';
import { Badge, Button, Card, Empty, Input, Menu, PageHeader, Switch } from '../../components/ui';
import { useFeedback } from '../../components/feedback';
import { PRICE_PERIODS, PlanForm } from './PlanForm';

function PriceList({ prices }: { prices: Plan['prices'] }) {
  const list = PRICE_PERIODS.filter((p) => prices?.[p.key] != null && prices[p.key] !== '' && Number(prices[p.key]) >= 0);
  if (!list.length) return <span className="muted small">未定价</span>;
  return (
    <div className="price-tags">
      {list.map((p) => (
        <span key={p.key} className="price-tag">
          <span>{p.label}</span>
          <b>¥{Number(prices![p.key]).toFixed(2).replace(/\.00$/, '')}</b>
        </span>
      ))}
    </div>
  );
}

const planLabels = { show: '显示', sell: '新购', renew: '续费' } as const;
type PlanFlag = keyof typeof planLabels;

export default function PlansPage() {
  const fb = useFeedback();
  const { data, loading, error: listError, reload, setData } = useAsync((signal) => api.get<{ data: Plan[] }>('/plan/fetch', { signal }).then((r) => r.data), []);
  const [editing, setEditing] = useState<Plan | 'new' | null>(null);
  const [q, setQ] = useState('');
  const [sortMode, setSortMode] = useState(false);
  const [order, setOrder] = useState<Plan[]>([]);
  const [savingOrder, setSavingOrder] = useState(false);

  const [toggling, setToggling] = useState(false);
  const locked = loading || !!listError || toggling;

  const rows = useMemo(() => {
    const list = sortMode ? order : data ?? [];
    const kw = q.trim().toLowerCase();
    return kw && !sortMode ? list.filter((p) => p.name.toLowerCase().includes(kw) || String(p.id) === kw) : list;
  }, [data, order, q, sortMode]);

  const refresh = () => {
    reload();
    loadPlans(true).catch(() => undefined);
  };

  // 筛选会卸载行，开关状态必须随套餐数据一起更新。
  const renderFlag = (plan: Plan, field: PlanFlag) => (
    <Switch
      checked={Boolean(plan[field])}
      disabled={locked || sortMode}
      label={<span className="sr-only">{plan.name} {planLabels[field]}</span>}
      onChange={async (value) => {
        if (locked || sortMode) return;
        setToggling(true);
        setData(list => list?.map(p => p.id === plan.id ? { ...p, [field]: value } : p) ?? null);
        try {
          await api.post('/plan/update', { id: plan.id, [field]: value });
          loadPlans(true).catch(() => undefined);
        } catch (e) {
          setData(list => list?.map(p => p.id === plan.id ? { ...p, [field]: plan[field] } : p) ?? null);
          fb.error(e);
          refresh();
        } finally {
          setToggling(false);
        }
      }}
    />
  );

  const move = (idx: number, delta: number) => {
    const next = [...order];
    const [it] = next.splice(idx, 1);
    next.splice(idx + delta, 0, it);
    setOrder(next);
  };

  const saveOrder = async () => {
    setSavingOrder(true);
    try {
      await api.post('/plan/sort', { ids: order.map((p) => p.id) });
      fb.success('排序已保存');
      setSortMode(false);
      refresh();
    } catch (e) {
      fb.error(e);
    } finally {
      setSavingOrder(false);
    }
  };

  const drop = async (p: Plan) => {
    const ok = await fb.confirm({
      title: `删除套餐「${p.name}」？`,
      description: '已有用户或订单、用于注册试用或仍有礼品卡可兑换的套餐无法删除。可以先隐藏套餐并关闭新购。',
      confirmText: '删除',
      danger: true,
    });
    if (!ok) return;
    try {
      await api.post('/plan/drop', { id: p.id });
      fb.success('已删除');
      refresh();
    } catch (e) {
      fb.error(e);
    }
  };

  const columns: Column<Plan>[] = [
    ...(sortMode
      ? [{
          key: 'move',
          title: '排序',
          render: (p: Plan) => {
            const i = order.findIndex((x) => x.id === p.id);
            return (
              <div className="row" style={{ gap: 2 }}>
                <button className="icon-btn" aria-label="上移" disabled={savingOrder || i === 0} onClick={() => move(i, -1)}><ArrowUp size={15} /></button>
                <button className="icon-btn" aria-label="下移" disabled={savingOrder || i === order.length - 1} onClick={() => move(i, 1)}><ArrowDown size={15} /></button>
              </div>
            );
          },
        }]
      : []),
    {
      key: 'name',
      title: '套餐',
      primary: true,
      render: (p) => (
        <div className="cell-user">
          <span className="entity-icon"><Boxes size={17} /></span>
          <div className="stack" style={{ gap: 3, minWidth: 0 }}>
            <div className="row" style={{ gap: 6, flexWrap: 'wrap' }}>
              <span className="cell-main">{p.name}</span>
              {(p.tags ?? []).slice(0, 3).map((t) => <Badge key={t} tone="accent">{t}</Badge>)}
            </div>
            <span className="cell-sub">#{p.id} · {p.group?.name ?? '未指定权限组'}</span>
          </div>
        </div>
      ),
    },
    {
      key: 'quota',
      title: '额度',
      render: (p) => (
        <div className="stack" style={{ gap: 2 }}>
          <span className="nowrap"><b>{p.transfer_enable ?? 0}</b> GB</span>
          <span className="cell-sub nowrap">
            {p.speed_limit ? `${p.speed_limit} Mbps` : '不限速'} · {p.device_limit ? `${p.device_limit} 台` : '设备不限'}
          </span>
        </div>
      ),
    },
    { key: 'prices', title: '价格', render: (p) => <PriceList prices={p.prices} /> },
    {
      key: 'users',
      title: '用户',
      align: 'right',
      render: (p) => (
        <div className="stack" style={{ gap: 2, alignItems: 'flex-end' }}>
          <span className="num"><b>{p.active_users_count ?? 0}</b><span className="muted"> / {p.users_count ?? 0}</span></span>
          <span className="cell-sub">{p.capacity_limit == null ? '有效 / 全部' :
            Number(p.capacity_limit) <= Number(p.active_users_count ?? 0) ? `已售罄 · 上限 ${p.capacity_limit}` : `上限 ${p.capacity_limit}`}</span>
        </div>
      ),
    },
    {
      key: 'reset',
      title: '流量重置',
      hideOnMobile: true,
      render: (p) => <span className="nowrap small">{RESET_METHODS.find((m) => m.value === (p.reset_traffic_method ?? null))?.label ?? '-'}</span>,
    },
    { key: 'show', title: '显示', render: (p) => renderFlag(p, 'show') },
    { key: 'sell', title: '新购', render: (p) => renderFlag(p, 'sell') },
    { key: 'renew', title: '续费', render: (p) => renderFlag(p, 'renew') },
    ...(sortMode
      ? []
      : [{
          key: 'actions',
          title: '',
          sticky: true,
          render: (p: Plan) => (
            <Menu
              items={[
                { label: '编辑', icon: <Pencil size={15} />, onClick: () => setEditing(p) },
                { divider: true, label: '' },
                { label: '删除', icon: <Trash2 size={15} />, danger: true, onClick: () => drop(p) },
              ]}
            />
          ),
        }]),
  ];

  return (
    <>
      <PageHeader
        title="套餐管理"
        description="「显示」控制用户端是否可见；「新购」「续费」分别控制能否购买和续费。点一行可编辑。"
        actions={
          sortMode ? (
            <>
              <Button variant="ghost" disabled={savingOrder} onClick={() => setSortMode(false)}>取消</Button>
              <Button variant="primary" loading={savingOrder} onClick={saveOrder}>保存排序</Button>
            </>
          ) : (
            <>
              <Button icon={<ArrowUpDown size={15} />} onClick={() => { setOrder(data ?? []); setSortMode(true); }} disabled={locked || !data?.length}>调整排序</Button>
              <Button variant="primary" icon={<Plus size={16} />} onClick={() => setEditing('new')}>添加套餐</Button>
            </>
          )
        }
      />
      <Card padded={false}>
        {!sortMode && (
          <div className="toolbar">
            <div className="search">
              <Search size={15} />
              <Input value={q} onChange={(e) => setQ(e.target.value)} placeholder="搜索套餐名称" />
            </div>
            <span className="toolbar-spacer" />
            <span className="muted small">共 {data?.length ?? 0} 个套餐</span>
          </div>
        )}
        {sortMode && <div className="bulk-bar">用箭头调整顺序，用户端按这个顺序展示套餐</div>}
        <DataTable
          columns={columns}
          rows={rows}
          rowKey={(p) => p.id}
          loading={loading}
          error={listError}
          onRetry={reload}
          onRowClick={sortMode ? undefined : (p) => setEditing(p)}
          empty={<Empty title={q ? '没有匹配的套餐' : '还没有套餐'} icon={<Boxes size={22} />} action={!q && <Button variant="primary" onClick={() => setEditing('new')}>添加套餐</Button>} />}
        />
      </Card>
      {editing && (
        <PlanForm
          plan={editing === 'new' ? null : editing}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null);
            refresh();
          }}
        />
      )}
    </>
  );
}
