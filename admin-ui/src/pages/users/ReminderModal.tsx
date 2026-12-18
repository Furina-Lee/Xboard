import { useState } from 'react';
import { Modal, useFeedback } from '../../components/feedback';
import { Button, Field, Input, Switch } from '../../components/ui';
import { api } from '../../lib/api';

export interface ReminderSettings {
  enabled: boolean;
  days: number;
  available: boolean;
}

type Preview = { advance: number; today: number };

export function ReminderModal({ settings, onClose, onSaved }: {
  settings: ReminderSettings;
  onClose: () => void;
  onSaved: () => void;
}) {
  const fb = useFeedback();
  const [enabled, setEnabled] = useState(settings.enabled);
  const [days, setDays] = useState(String(settings.days));
  const [preview, setPreview] = useState<Preview | null>(null);
  const [pending, setPending] = useState<'preview' | 'save' | null>(null);
  const [error, setError] = useState('');
  const busy = pending !== null;

  async function submit(dryRun: boolean) {
    if (busy) return;
    const n = Number(days);
    if (!days.trim() || !Number.isInteger(n) || n < 0 || n > 30) {
      setError('提前天数需为 0 至 30 的整数');
      return;
    }

    setError('');
    setPending(dryRun ? 'preview' : 'save');
    try {
      const payload = { enabled, days: n, preview: dryRun };
      if (dryRun) {
        setPreview(null);
        const result = await api.post<{ data: Preview }>('/user/reminders', payload);
        setPreview(result.data);
      } else {
        await api.post('/user/reminders', payload);
        fb.success('到期提醒设置已保存');
        onSaved();
      }
    } catch (e) {
      setError(e instanceof Error ? e.message : '无法处理到期提醒，请稍后重试');
    } finally {
      setPending(null);
    }
  }

  return (
    <Modal open title="Telegram 到期提醒" subtitle="全站设置，独立于用户列表筛选条件" width={500}
      onClose={() => { if (!busy) onClose(); }}
      footer={<>
        <Button disabled={busy} onClick={onClose} variant="ghost">取消</Button>
        <Button disabled={busy} loading={pending === 'preview'} onClick={() => submit(true)}>预览人数</Button>
        <Button disabled={busy || (enabled && !settings.available)} loading={pending === 'save'} variant="primary" onClick={() => submit(false)}>保存设置</Button>
      </>}
    >
      <div className="stack" style={{ gap: 16 }}>
        <Switch label="启用 Telegram 到期提醒" checked={enabled} onChange={setEnabled} disabled={busy || (!settings.available && !enabled)} />
        {!settings.available && <div className="small text-warning">请先在系统配置中启用并配置 Telegram 机器人。当前仍可预览人数。</div>}
        <Field label="提前提醒天数" hint="设为 0 或 1 时，仅在最后 24 小时提醒。设为 2 至 30 时，提前提醒和最后 24 小时提醒各发一次。">
          <Input type="number" aria-label="提前提醒天数" value={days} disabled={busy} min={0} max={30} suffix="天"
            onChange={(e) => { setDays(e.target.value); setPreview(null); setError(''); }} />
        </Field>
        <div className="small muted">仅通知已绑定 Telegram 且允许到期提醒的用户。预览不会发送消息或保存设置。</div>
        {preview && <div role="status" className="ops-reminder-count">提前提醒 <b>{preview.advance}</b> 人 · 最后 24 小时 <b>{preview.today}</b> 人</div>}
        {error && <div role="alert" className="form-error">{error}</div>}
      </div>
    </Modal>
  );
}
