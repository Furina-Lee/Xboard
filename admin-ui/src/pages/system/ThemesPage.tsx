import { useRef, useState } from 'react';
import { Check, Palette, Settings2, Trash2, Upload } from 'lucide-react';
import { api } from '../../lib/api';
import { useAsync } from '../../lib/hooks';
import type { ThemeInfo } from '../../lib/types';
import { Badge, Button, Card, Empty, Field, Input, LoadFailure, Menu, PageHeader, Select, Spinner, Textarea } from '../../components/ui';
import { Drawer, useFeedback } from '../../components/feedback';

interface ThemesResp {
  themes: Record<string, Omit<ThemeInfo, 'name'> & { name?: string }>;
  active: string;
}

function previewImages(t: ThemeInfo): string[] {
  const img = t.images as unknown;
  if (Array.isArray(img)) return img.filter(Boolean).map(String);
  if (typeof img === 'string' && img) return img.split(',').map((s) => s.trim()).filter(Boolean);
  return [];
}

function ThemeConfigDrawer({ themeKey, theme, onClose }: { themeKey: string; theme: ThemeInfo; onClose: () => void }) {
  const fb = useFeedback();
  const { data: values, setData: setValues, loading, error: loadError, reload } = useAsync(
    (signal) => api.post<{ data: Record<string, string> | null }>('/theme/getThemeConfig', { name: themeKey }, { signal })
      .then((r) => r.data ?? {}),
    [themeKey],
  );
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const submit = async () => {
    if (busy || loading || loadError || !values || !configs.length) return;
    setBusy(true);
    setError('');
    try {
      await api.post('/theme/saveThemeConfig', { name: themeKey, config: values });
      fb.success('主题配置已保存');
      onClose();
    } catch (e) {
      setError(e instanceof Error ? e.message : '保存失败');
    } finally {
      setBusy(false);
    }
  };

  const configs = theme.configs ?? [];
  return (
    <Drawer submitting={busy} open title={`${theme.name || themeKey} 主题设置`} subtitle="修改后用户端刷新即可看到效果" onClose={onClose} width={620}
      footer={<><Button variant="ghost" disabled={busy} onClick={onClose}>取消</Button><Button variant="primary" loading={busy} disabled={loading || !!loadError || !values || !configs.length} onClick={submit}>保存</Button></>}
    >
      {loading ? <Spinner /> : loadError || !values ? <LoadFailure title="主题设置加载失败" error={loadError} onRetry={reload} /> : configs.length === 0 ? <Empty title="这个主题没有可配置的项目" /> : (
        <form className="form-grid" onSubmit={(e) => { e.preventDefault(); submit(); }}>
          {configs.map((c) => {
            const v = values[c.field_name] ?? c.default_value ?? '';
            const set = (x: string) => setValues((s) => ({ ...s, [c.field_name]: x }));
            return (
              <Field key={c.field_name} label={c.label} full>
                {c.field_type === 'select' ? (
                  <Select value={v} onChange={(e) => set(e.target.value)}>
                    {!v && <option value="">{c.placeholder || '请选择'}</option>}
                    {Object.entries(c.select_options ?? {}).map(([k, label]) => <option key={k} value={k}>{label}</option>)}
                  </Select>
                ) : c.field_type === 'textarea' ? (
                  <Textarea className="mono" rows={6} value={v} placeholder={c.placeholder} onChange={(e) => set(e.target.value)} />
                ) : (
                  <Input value={v} placeholder={c.placeholder} onChange={(e) => set(e.target.value)} />
                )}
              </Field>
            );
          })}
          {error && <div className="form-error field-full" role="alert">{error}</div>}
        </form>
      )}
    </Drawer>
  );
}

interface AdminThemes { themes: string[]; selected: string }

function LegacyThemes() {
  const fb = useFeedback();
  const [busy, setBusy] = useState(false);
  const fileRef = useRef<HTMLInputElement>(null);
  const { data, setData, loading, reload } = useAsync((signal) => api.get<AdminThemes>('/admin-theme', { signal }), []);
  const change = async (input: string | File) => {
    setBusy(true);
    try {
      if (typeof input === 'string') {
        const saved = await api.post<AdminThemes>('/admin-theme/select', { id: input });
        if (saved.selected !== input || !saved.themes?.includes(input)) throw new Error('未能确认保存结果，请刷新后核对');
        setData(saved);
        fb.success('旧版后台主题已生效');
      } else {
        const form = new FormData();
        form.append('theme', input);
        const saved = await api.post<AdminThemes>('/admin-theme/upload', form);
        if (!Array.isArray(saved.themes) || !saved.themes.includes(saved.selected)) throw new Error('未能确认主题上传结果，请刷新后核对');
        setData(saved);
        fb.success('主题已上传');
      }
    } catch (e) {
      fb.error(e);
    } finally {
      setBusy(false);
    }
  };
  return (
    <Card>
      <div className="stack" style={{ padding: 18, gap: 12 }}>
        <strong>旧版后台主题</strong>
        <span className="muted small">旧版所有管理员共用。新版界面风格可在顶栏或手机菜单单独切换。</span>
        <div className="row" style={{ flexWrap: 'wrap', gap: 10 }}>
          {loading ? <Spinner /> : data?.themes ? (
            <Select aria-label="旧版后台主题" disabled={busy} value={data.selected} onChange={(e) => change(e.target.value)}>
              {data.themes.map((id) => <option key={id} value={id}>{id}</option>)}
            </Select>
          ) : <Button onClick={reload}>重新读取主题</Button>}
          <input ref={fileRef} type="file" accept=".json,application/json" hidden onChange={(e) => {
            const file = e.target.files?.[0];
            e.target.value = '';
            if (file) change(file);
          }} />
          <Button icon={<Upload size={16} />} disabled={busy} onClick={() => fileRef.current?.click()}>导入 JSON 主题</Button>
        </div>
      </div>
    </Card>
  );
}

export default function ThemesPage() {
  const fb = useFeedback();
  const { data, loading, error, reload } = useAsync((signal) => api.get<{ data: ThemesResp }>('/theme/getThemes', { signal }).then((r) => r.data), []);
  const [configuring, setConfiguring] = useState<string | null>(null);
  const [switching, setSwitching] = useState<string | null>(null);
  const [uploading, setUploading] = useState(false);
  const fileRef = useRef<HTMLInputElement>(null);

  const themes: Array<[string, ThemeInfo]> = Object.entries(data?.themes ?? {}).map(([k, t]) => [k, { ...t, name: t.name || k } as ThemeInfo]);
  const active = data?.active;

  const activate = async (key: string) => {
    setSwitching(key);
    try {
      // 与旧后台一致：切换主题就是保存 frontend_theme，后端会顺带刷新主题文件
      await api.post('/config/save', { frontend_theme: key });
      fb.success('主题已切换');
      reload();
    } catch (e) {
      fb.error(e);
    } finally {
      setSwitching(null);
    }
  };

  const drop = async (key: string) => {
    const ok = await fb.confirm({ title: `删除主题「${key}」？`, description: '会删除主题文件和它的配置，无法恢复。', confirmText: '删除', danger: true, typeToConfirm: key });
    if (!ok) return;
    try {
      await api.post('/theme/delete', { name: key });
      fb.success('主题已删除');
      reload();
    } catch (e) {
      fb.error(e);
    }
  };

  const upload = async (file: File) => {
    if (!/\.zip$/i.test(file.name)) return fb.toast('主题包必须是 zip 文件', 'error');
    if (file.size > 10 * 1024 * 1024) return fb.toast('主题包不能超过 10MB', 'error');
    setUploading(true);
    try {
      await api.upload('/theme/upload', file);
      fb.success('主题已上传');
      reload();
    } catch (e) {
      fb.error(e);
    } finally {
      setUploading(false);
      if (fileRef.current) fileRef.current.value = '';
    }
  };

  const current = configuring ? themes.find(([k]) => k === configuring) : null;
  return (
    <>
      <PageHeader
        title="主题配置"
        description="用户端使用的前端主题。系统主题不能删除，正在使用的主题需要先切换到其他主题才能删除。"
        actions={<>
          <input ref={fileRef} type="file" accept=".zip,application/zip" hidden onChange={(e) => e.target.files?.[0] && upload(e.target.files[0])} />
          <Button variant="primary" icon={<Upload size={16} />} loading={uploading} onClick={() => fileRef.current?.click()}>上传主题</Button>
        </>}
      />
      <LegacyThemes />
      <h2>用户端主题</h2>
      {loading ? <Card><Spinner /></Card> : error ? <Card><LoadFailure title="用户端主题加载失败" error={error} onRetry={reload} /></Card> : themes.length === 0 ? (
        <Card><Empty title="没有可用的主题" icon={<Palette size={22} />} /></Card>
      ) : (
        <div className="theme-grid">
          {themes.map(([key, t]) => {
            const imgs = previewImages(t);
            const isActive = key === active;
            return (
              <Card key={key} padded={false} className={`theme-card${isActive ? ' is-active' : ''}`}>
                <div className="theme-cover" style={imgs[0] ? { backgroundImage: `url("${encodeURI(imgs[0])}")` } : undefined}>
                  {!imgs[0] && <Palette size={30} />}
                  {isActive && <span className="theme-active"><Check size={13} />使用中</span>}
                </div>
                <div className="theme-body">
                  <div className="row" style={{ gap: 8, justifyContent: 'space-between' }}>
                    <b className="theme-name">{t.name}</b>
                    <span className="row" style={{ gap: 6 }}>
                      {t.version && <span className="code-chip">v{t.version}</span>}
                      <Badge tone={t.is_system ? 'info' : 'neutral'}>{t.is_system ? '系统' : '自定义'}</Badge>
                    </span>
                  </div>
                  <p className="theme-desc">{t.description || '没有描述'}</p>
                  <div className="theme-actions">
                    <Button size="sm" variant={isActive ? 'secondary' : 'primary'} disabled={isActive || !!switching} loading={switching === key} onClick={() => activate(key)}>
                      {isActive ? '当前主题' : '启用'}
                    </Button>
                    <Button size="sm" variant="ghost" icon={<Settings2 size={14} />} onClick={() => setConfiguring(key)}>主题设置</Button>
                    {t.can_delete && !isActive && (
                      <Menu items={[{ label: '删除主题', icon: <Trash2 size={15} />, danger: true, onClick: () => drop(key) }]} />
                    )}
                  </div>
                </div>
              </Card>
            );
          })}
        </div>
      )}
      {current && <ThemeConfigDrawer key={current[0]} themeKey={current[0]} theme={current[1]} onClose={() => setConfiguring(null)} />}
    </>
  );
}
