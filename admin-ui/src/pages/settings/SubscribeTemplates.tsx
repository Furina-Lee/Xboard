import { useEffect, useMemo, useState } from 'react';
import { RotateCcw, Save, TriangleAlert } from 'lucide-react';
import { api, ApiError } from '../../lib/api';
import { Button, Tabs } from '../../components/ui';
import { useFeedback } from '../../components/feedback';
import { SUBSCRIBE_TEMPLATES, type Values } from './schema';

type TplKey = (typeof SUBSCRIBE_TEMPLATES)[number]['key'];

function templateProblem(key: TplKey, text: string) {
  if (!text.trim()) return '模板不能为空';
  if (key === 'subscribe_template_singbox') {
    try {
      const config = JSON.parse(text);
      if (!Array.isArray(config?.outbounds)) return 'Sing-box 模板需要 outbounds 数组';
    } catch {
      return 'JSON 格式有误，请检查括号、引号和逗号';
    }
  }
  if (key === 'subscribe_template_loon' && text.split('{{PROXIES}}').length !== 2) {
    return 'Loon 模板必须在 [Proxy] 段独占一行填写 {{PROXIES}}，且只出现一次';
  }
  return '';
}

/** 订阅模板：每个客户端一个大文本框，只提交改动过的模板 */
export function SubscribeTemplates({ original, onSaved, onDirty }: { original: Values; onSaved: (patch: Values) => void; onDirty: (n: number) => void }) {
  const fb = useFeedback();
  const [active, setActive] = useState<TplKey>('subscribe_template_clash');
  const [values, setValues] = useState<Values>(original);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const patch = useMemo(() => {
    const out: Values = {};
    for (const t of SUBSCRIBE_TEMPLATES) if ((values[t.key] ?? '') !== (original[t.key] ?? '')) out[t.key] = values[t.key] ?? '';
    return out;
  }, [values, original]);
  const dirtyCount = Object.keys(patch).length;
  useEffect(() => { onDirty(dirtyCount); }, [dirtyCount, onDirty]);
  useEffect(() => () => onDirty(0), [onDirty]);

  const tpl = SUBSCRIBE_TEMPLATES.find((t) => t.key === active)!;
  const text: string = values[active] ?? '';
  const lines = text ? text.split('\n').length : 0;
  const problem = useMemo(() => templateProblem(active, text), [active, text]);

  const save = async () => {
    if (!dirtyCount || busy) return;
    for (const { key } of SUBSCRIBE_TEMPLATES) {
      if (key in patch && templateProblem(key, patch[key])) {
        setError('');
        setActive(key);
        return;
      }
    }
    setBusy(true);
    setError('');
    try {
      await api.post('/config/save', patch);
      fb.success(`已保存 ${dirtyCount} 个模板`);
      onSaved(patch);
    } catch (e) {
      if (e instanceof ApiError) {
        const invalid = SUBSCRIBE_TEMPLATES.find(({ key }) => e.body?.errors?.[key] || e.body?.error?.[key]);
        if (invalid) setActive(invalid.key);
      }
      setError(e instanceof Error ? e.message : '保存失败');
    } finally {
      setBusy(false);
    }
  };

  return (
    <form className="settings-form" onSubmit={(e) => { e.preventDefault(); save(); }}>
      <div className="settings-group">
        <Tabs
          value={active}
          onChange={setActive}
          items={SUBSCRIBE_TEMPLATES.map((t) => ({
            value: t.key,
            label: <>{t.label}{(values[t.key] ?? '') !== (original[t.key] ?? '') && <span className="dirty-dot" title="已修改，尚未保存" />}</>,
          }))}
        />
        <div className="tpl-meta">
          <span className="code-chip">{tpl.lang}</span>
          <span>{lines} 行</span>
          {problem && <span className="text-danger row" role="alert" style={{ gap: 4 }}><TriangleAlert size={13} />{problem}</span>}
          {!problem && active === 'subscribe_template_loon' && <span>{'请保留 [Proxy] 段的 {{PROXIES}}，节点名称使用 {{PROXY_NAMES}}'}</span>}
        </div>
        <textarea
          className="input textarea mono tpl-editor"
          aria-label={`${tpl.label} 订阅模板`}
          spellCheck={false}
          value={text}
          aria-invalid={!!problem}
          onChange={(e) => {
            const next = e.target.value;
            setError('');
            setValues((s) => ({ ...s, [active]: next }));
          }}
          onKeyDown={(e) => {
            // Tab 键插入两个空格，而不是跳出编辑框
            if (e.key !== 'Tab' || e.shiftKey) return;
            e.preventDefault();
            const el = e.currentTarget;
            const { selectionStart: a, selectionEnd: b } = el;
            const next = text.slice(0, a) + '  ' + text.slice(b);
            setValues((s) => ({ ...s, [active]: next }));
            requestAnimationFrame(() => { el.selectionStart = el.selectionEnd = a + 2; });
          }}
        />
      </div>
      {error && <div className="form-error" role="alert" style={{ margin: '0 20px 16px' }}>{error}</div>}
      <div className={`save-bar${dirtyCount ? ' is-dirty' : ''}`}>
        <span className="save-bar-text">{dirtyCount ? `有 ${dirtyCount} 个模板尚未保存` : '所有修改都已保存'}</span>
        <Button variant="ghost" icon={<RotateCcw size={15} />} disabled={!dirtyCount || busy} onClick={() => { setValues(original); setError(''); }}>撤销修改</Button>
        <Button type="submit" variant="primary" icon={<Save size={15} />} loading={busy} disabled={!dirtyCount}>保存</Button>
      </div>
    </form>
  );
}
