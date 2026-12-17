// Legacy admin operations. All API content is inserted as text or validated attributes.
(() => {
  'use strict';
  if (!window.settings?.experimental_features || customElements.get('xboard-operations')) return;

  function el(tag, css, ...children) {
    const node = document.createElement(tag);
    if (css) node.className = css;
    node.append(...children.filter(x => x != null));
    return node;
  }
  const div = (css, ...children) => el('div', css, ...children);
  const hint = text => el('span', 'xo-muted', text);
  const tag = (text, tone = '') => el('span', 'xo-tag ' + tone, text);
  const box = (...content) => div('xo-box', ...content);
  const row = (...children) => div('xo-row', ...children);
  const kpi = (label, val, sub) => box(hint(label), el('strong', 'xo-value', String(val)), hint(sub));
  const num = v => Number(v).toLocaleString('zh-CN', {maximumFractionDigits: 2});
  const bytes = value => {
    const n = Math.max(0, Number(value) || 0);
    const u = Math.min(5, Math.max(0, Math.floor(Math.log(n || 1) / Math.log(1024))));
    return num(n / 1024 ** u) + ' ' + ['B', 'KB', 'MB', 'GB', 'TB', 'PB'][u];
  };
  const day = timestamp => new Date(timestamp * 1000).toLocaleDateString('zh-CN');
  const now = () => Math.floor(Date.now() / 1000);
  const status = {active: '使用中', expiring: '待续费', standby: '备用', terminated: '已退订'};
  const cycles = {monthly: '月付', quarterly: '季付', semiannually: '半年付', yearly: '年付'};
  const paths = {trend: '/server/trend/overview', vps: '/vps/fetch', alerts: '/alert/fetch', banner: '/alert/fetch'};
  const sections = {trend: '节点趋势', vps: 'VPS 资产', alerts: '告警中心'};
  const targets = {'/vps': 'server/vps', '/tickets': 'user/ticket', '/commission': 'finance/order',
    '/server-trend': 'server/trend', '/system': '', '/mail-log': 'config/system/email'};

  function button(text, click, kind = '') {
    const b = el('button', 'xo-button ' + kind, text);
    b.type = 'button';
    b.addEventListener('click', click);
    return b;
  }
  function link(label, path) {
    const a = el('a', 'xo-link', label);
    a.href = '#/' + path;
    return a;
  }
  function input(type, label) {
    const control = el('input', 'xo-field');
    control.type = type;
    control.setAttribute('aria-label', label);
    return control;
  }
  function select(choices, label) {
    const control = el('select', 'xo-field');
    control.setAttribute('aria-label', label);
    for (const [key, title] of Object.entries(choices)) control.add(new Option(title, key));
    return control;
  }
  function quota(used, cap, format) {
    if (!(cap > 0)) return hint('未设上限');
    if (used == null) return hint('未录入 / ' + format(cap));
    const meter = el('progress', used >= .9 * cap ? 'xo-high' : '');
    meter.max = cap;
    meter.value = used;
    const info = format(used) + ' / ' + format(cap) + ' · ' + num(used / cap * 100) + '%';
    meter.setAttribute('aria-label', info);
    return div('xo-stack', hint(info), meter);
  }
  // Missing slots stay blank. Individual bars expose their sample via a native tooltip.
  function plot(values, label, format, tick) {
    if (!values.some(n => n != null)) return div('xo-empty', '等待采样');
    const chart = div('xo-bars');
    const peak = Math.max(1, ...values);
    chart.setAttribute('role', 'img');
    chart.setAttribute('aria-label', label + '，峰值 ' + format(Math.max(...values)));
    values.forEach((v, i) => {
      const bar = el('i', v == null ? 'xo-missing' : '');
      bar.style.height = v == null ? '0' : Math.max(1, v * 100 / peak) + '%';
      const slot = div('xo-slot', bar);
      slot.title = tick(i) + ' · ' + (v == null ? '暂无采样' : format(v));
      chart.append(slot);
    });
    return chart;
  }

  function chart(values, title, format, tick) {
    const valid = values.filter(v => v != null);
    if (!valid.length) return div('xo-empty','等待下一次采样');
    const peak = Math.max(...valid);
    const top = Math.max(1,peak);
    const surface = div('xo-surface');
    const point = (i,v) => [i * 600 / (values.length - 1), 146 - v * 133 / top];
    const svg = document.createElementNS('http://www.w3.org/2000/svg','svg');
    svg.setAttribute('viewBox','0 0 600 150');
    svg.setAttribute('preserveAspectRatio','none');
    svg.setAttribute('aria-hidden','true');
    const legend = hint('峰值 '+format(peak));
    const setPoint = i => {
      const value=values[i];
      legend.textContent=tick(i)+' · '+(value == null?'暂无采样':format(value));
      const [x,y]=point(i,value||0);
      cursor.style.left=x/6+'%';
      cursor.style.top=y/1.5+'%';
      cursor.hidden = value == null;
    };
    const cursor = div('xo-dot');
    cursor.hidden = true;
    surface.tabIndex = 0;
    surface.setAttribute('role','img');
    surface.setAttribute('aria-label',title+'，峰值 '+format(peak)+'。使用左右方向键查看。');
    let pos=values.length-1;
    surface.onpointermove=surface.onpointerdown=e=>{
      const rect=surface.getBoundingClientRect();
      pos=Math.min(values.length-1,Math.max(0,Math.round((values.length-1)*(e.clientX-rect.left)/rect.width)));
      setPoint(pos);
    };
    surface.onkeydown=e=>{
      if (!['ArrowLeft','ArrowRight'].includes(e.key)) return;
      e.preventDefault();
      pos=Math.max(0,Math.min(values.length-1,pos+(e.key==='ArrowRight'?1:-1)));
      setPoint(pos);
    };
    surface.onpointerleave=surface.onblur=()=>{cursor.hidden=true;legend.textContent='峰值 '+format(peak);};
    let segment=[];
    values.forEach((v,i)=>{
      if (v == null) return;
      segment.push(point(i,v));
      if (values[i+1]!=null) return;
      if (segment.length===1) {
        const single=div('xo-dot');
        single.style.left=segment[0][0]/6+'%';
        single.style.top=segment[0][1]/1.5+'%';
        surface.append(single);
      } else {
        for (const fill of [true,false]) {
          const line=document.createElementNS(svg.namespaceURI,fill?'polygon':'polyline');
          const pts=fill?[[segment[0][0],150],...segment,[segment.at(-1)[0],150]]:segment;
          line.setAttribute('points',pts.map(p=>p.join(',')).join(' '));
          svg.append(line);
        }
      }
      segment=[];
    });
    surface.append(svg,cursor);
    return div('xo-stack',row(hint('0 – '+format(peak)),legend),surface,
      row(...[0,1,2,3].map(i=>hint(tick(Math.round(i*(values.length-1)/3))))));
  }

  class Operations extends HTMLElement {
    connectedCallback() {
      this.page = this.getAttribute('page');
      if (!paths[this.page]) return;
      this.life = new AbortController();
      this.load();
      if (['banner', 'alerts'].includes(this.page)) {
        this.timer = setInterval(() => { if (!document.hidden) this.load(true); }, 60000);
      }
    }
    disconnectedCallback() {
      clearInterval(this.timer);
      this.life?.abort();
      this.modal?.close();
    }
    async request(path, body) {
      const session = JSON.parse(localStorage.getItem('XBOARD_ACCESS_TOKEN') || 'null');
      if (!session?.value || (session.expire && session.expire < Date.now())) throw Error('请重新登录后台');
      const headers = {Accept: 'application/json', Authorization: session.value};
      if (body) headers['Content-Type'] = 'application/json';
      const res = await fetch('/api/v2/' + window.settings.secure_path + path, {
        signal: this.life.signal, method: body ? 'POST' : 'GET', headers,
        cache: 'no-store', body: body ? JSON.stringify(body) : undefined,
      });
      if (res.status === 404) throw Error('实验性功能未开启，请在系统配置 → 站点设置中开启后刷新页面。');
      const payload = await res.json();
      if (!res.ok || payload.status === 'fail') {
        throw Error(Object.values(payload.errors || {}).flat()[0] || payload.message || '操作失败');
      }
      return payload.data;
    }
    async load(silent = false) {
      if (this.busy) return;
      this.busy = true;
      const banner = this.page === 'banner';
      if (!silent && !banner) this.replaceChildren(hint('正在读取…'));
      try {
        const data = await this.request(paths[this.page]);
        if (!this.isConnected) return;
        if (banner) {
          this.hidden = !data.length;
          this.replaceChildren(...(data.length ? [div('xo-banner', tag(data.length + ' 项提醒', data[0].level),
            el('span', '', data.slice(0, 3).map(x => x.title).join(' · ')), link('查看告警 →', 'server/alerts'))] : []));
          return;
        }
        const action = button('刷新', () => this.load());
        const head = row(el('h1', 'xo-title', sections[this.page]), div('xo-actions', action));
        this.replaceChildren(head);
        this[this.page](data, head.lastChild);
      } catch (err) {
        if (err.name !== 'AbortError') {
          if (banner) this.hidden = true;
          else this.replaceChildren(row(hint(err.message), button('重试', () => this.load())));
        }
      } finally {this.busy = false;}
    }

    alerts(alerts) {
      this.append(hint('每分钟更新。节点掉线和恢复通知使用系统已有的 Telegram 机器人及管理员绑定。'));
      if (!alerts.length) this.append(box('当前没有需要处理的告警。'));
      for (const alert of alerts) {
        const tone = {danger: '紧急', warning: '注意', info: '提示'}[alert.level];
        const heading = row(div('xo-actions', tag(tone, alert.level), el('strong', '', alert.title)));
        if (Object.hasOwn(targets, alert.link)) heading.append(link('查看 →', targets[alert.link]));
        const card = box(heading);
        if (alert.detail) card.append(hint(alert.detail));
        if (alert.items.length) card.append(el('ul', 'xo-list', ...alert.items.map(x => el('li', '', x))));
        this.append(card);
      }
    }

    trend({nodes, hour_start, day_start}) {
      const main = nodes.filter(n => !n.parent_id);
      const down = main.filter(n => n.last_check_at && !n.is_online);
      const sum = (key, list = nodes) => list.reduce((a, n) => a + n[key], 0);
      const hour = i => new Date((hour_start + i * 3600) * 1000).getHours() + ':00';
      const date = i => { const d = new Date(day_start * 1000); d.setDate(d.getDate() + i); return d.toLocaleDateString('zh-CN',{month:'numeric',day:'numeric'}); };
      this.append(hint('启用的节点每 5 分钟采样一次，保留 30 天。超过 10 分钟未收到心跳视为离线。子节点共用主节点心跳。'));
      if (!nodes.length) { this.append(box('暂无启用的节点')); return; }
      this.append(div('xo-stats',
        kpi('当前在线人数', num(sum('online', main)), '主节点合计，跨节点未去重'),
        kpi('掉线主节点', down.length, main.filter(n => n.is_online).length + ' / ' + main.length + ' 个主节点在线'),
        kpi('今日流量', bytes(sum('traffic_today')), '本月 ' + bytes(sum('traffic_month'))),
        kpi('流量将用完', nodes.filter(n => n.transfer_enable && n.u+n.d >= .9*n.transfer_enable).length, '用量达到上限的 90%')));
      const hours = Array.from({length: 24}, (_, i) => {
        const series = main.map(n => n.online_24h[i]).filter(v => v != null);
        return series.length ? series.reduce((a,b) => a+b, 0) : null;
      });
      const daily = Array.from({length: 14}, (_, i) => nodes.reduce((a, n) => a + n.traffic_14d[i], 0));
      this.append(div('xo-charts',
        box(row(el('strong', '', '近 24 小时在线人数'), hint('各主节点小时峰值之和')),
          chart(hours, '在线人数', num, hour)),
        box(row(el('strong', '', '近 14 天流量'), hint('所有节点')),
          chart(daily, '流量', bytes, date))));
      const search = input('search','搜索节点');
      search.placeholder = '搜索节点或协议';
      const sort = select({traffic_today:'今日流量',online:'在线人数',offline_minutes_7d:'掉线时长'}, '排序');
      const body = el('tbody');
      const cols = ['节点','在线人数 · 24 小时','近 7 天掉线','今日 · 14 天','7 天 / 本月','已用 / 上限'];
      const draw = () => {
        const list = nodes.filter(n => (n.name+' '+n.type).toLowerCase().includes(search.value.trim().toLowerCase()));
        list.sort((a,b)=>(b[sort.value] ?? -1)-(a[sort.value] ?? -1));
        body.replaceChildren(...list.map(n => {
          const last = n.last_check_at;
          const state = !last ? tag('未上报') : n.is_online ? tag('在线','good') : tag('离线','danger');
          const met = n.samples_7d;
          const time = met ? Math.floor(n.offline_minutes_7d/60)+' 小时 '+n.offline_minutes_7d%60+' 分' : '暂无采样';
          return el('tr','',
            el('td','',el('strong','',n.name),div('xo-actions',state,hint(n.type+(n.parent_id?' · 子节点':'')))),
            el('td','',num(n.online),plot(n.online_24h,n.name,num,hour)),
            el('td','',n.parent_id ? '同主节点' : time,div('',hint(met+' 个样本'))),
            el('td','',bytes(n.traffic_today),plot(n.traffic_14d,n.name,bytes,date)),
            el('td','',bytes(n.traffic_7d),div('',hint(bytes(n.traffic_month)))),
            el('td','',quota(n.u+n.d,n.transfer_enable,bytes)));
        }));
        if (!list.length) {const td=el('td','','没有匹配的节点');td.colSpan=cols.length;body.append(el('tr','',td));}
      };
      search.oninput = sort.onchange = draw;
      draw();
      this.append(box(row(el('strong','','各节点'),div('xo-actions',search,sort)),
        div('xo-scroll', el('table','',el('thead','',el('tr','',...cols.map(c=>el('th','',c)))),body)),
        hint('掉线分钟数按离线样本估算，缺失采样不计入。悬停柱形可看单个时段数值。')));
    }
    vps({items, summary, machines}, actions) {
      const s = summary;
      const edit = (a = {}) => this.editAsset(a, machines);
      actions.append(button('设置汇率', () => this.rates(s.rates)), button('添加 VPS', () => edit(), 'primary'));
      this.append(hint('管理供应商、账单与续费。已用流量由管理员录入，可通过 vps:import 批量导入。请勿填写密码、密钥或带登录凭据的链接。'),
        div('xo-stats', kpi('机器总数', s.total, '另有 '+s.terminated+' 台已退订'),
          kpi('折算月成本', '¥'+num(s.monthly_cost_cny), Object.entries(s.monthly_cost).map(([c,v]) => c+' '+num(v)).join(' · ') || '未录入费用'),
          kpi('30 天内到期', s.expiring_30d, '已过期 '+s.expired+' 台'),
          kpi('流量告急',items.filter(a => a.status!=='terminated' && a.traffic_quota_gb && a.traffic_used_gb>=.9*a.traffic_quota_gb).length,'已用 ≥ 90%')));
      const search = input('search', '搜索资产');
      search.placeholder = '名称、IP、地区或备注';
      const filter = select({'':'全部状态',soon:'30 天内到期',expired:'已过期',...status},'状态');
      const providers = select({'':'全部商家',...Object.fromEntries(items.map(a=>[a.provider,a.provider]))},'商家');
      const grid = div('xo-assets');
      const draw = () => {
        const list = items.filter(a=>{
          const days = a.expires_at ? (a.expires_at-now())/86400 : Infinity;
          const period = filter.value === 'soon' ? days>0 && days<=30 : days<=0;
          const match = ['soon','expired'].includes(filter.value) ? a.status!=='terminated' && period : !filter.value || a.status===filter.value;
          return match && (!providers.value || a.provider===providers.value) &&
            [a.name,a.ip,a.notes,a.region,a.machine_name,a.purpose].join(' ').toLowerCase().includes(search.value.trim().toLowerCase());
        });
        grid.replaceChildren(...list.map(a=>this.assetCard(a,edit)));
        if (!list.length) grid.append(box(items.length ? '没有匹配的资产' : '还没有资产。点击「添加 VPS」录入第一台机器。'));
      };
      filter.onchange = providers.onchange = search.oninput = draw;
      this.append(div('xo-actions',search,filter,providers),grid);
      draw();
    }
    assetCard(a, edit) {
      const cost = a.price_amount == null ? '费用未录入' : a.price_currency+' '+num(a.price_amount)+' · '+cycles[a.billing_cycle];
      const card = box(row(el('strong','',a.name),tag(status[a.status],a.status==='active'?'good':'')),
        hint([a.provider,a.region,a.product,a.purpose].filter(Boolean).join(' · ')));
      if (a.expires_at && a.status!=='terminated') {
        const left = Math.ceil((a.expires_at-now())/86400);
        const text = a.expires_at<=now() ? '已到期' : a.auto_renew ? '自动续费' : '剩余 '+left+' 天';
        card.append(row(day(a.expires_at)+' 到期',tag(text,a.expires_at<=now() || (!a.auto_renew && left<=3) ? 'danger' : !a.auto_renew && left<=7 ? 'warning':'')));
      } else card.append(hint(a.status==='terminated'?'已停止计费':'未设置到期时间'));
      card.append(row(cost, hint(a.monthly_cost == null ? '' : '每月 '+num(a.monthly_cost)+' '+a.price_currency)),
        div('',[a.ip,a.machine_name].filter(Boolean).join(' · ') || '未关联机器'),
        hint([a.cpu,a.ram,a.disk,a.bandwidth].filter(Boolean).join(' · ')),
        quota(a.traffic_used_gb,a.traffic_quota_gb,n=>num(n)+' GB'));
      if (a.notes) card.append(hint(a.notes));
      const footer=div('xo-actions',button('编辑',()=>edit(a)),button('删除',()=>this.removeAsset(a),'danger'));
      if (a.panel_url && /^https?:\/\//i.test(a.panel_url)) {
        const aLink=el('a','xo-link','商家面板 ↗');
        aLink.href=a.panel_url;
        aLink.target='_blank';
        aLink.rel='noreferrer noopener';
        footer.append(aLink);
      }
      card.append(footer);
      return card;
    }
    dialog(title, content, submitLabel, submit) {
      const modal = el('dialog','xo-modal');
      this.modal = modal;
      modal.setAttribute('aria-label', title);
      const error=div('xo-error');
      error.setAttribute('role','alert');
      const save=el('button','xo-button '+(submitLabel==='删除'?'danger':'primary'),submitLabel);
      const cancel=button('取消',()=>modal.close());
      const form=el('form','',el('h2','xo-title',title),content,error,div('xo-actions',cancel,save));
      form.onsubmit=async e=>{
        e.preventDefault();
        if (save.disabled) return;
        save.disabled=cancel.disabled=true;
        error.textContent='';
        try {
          await submit(Object.fromEntries(new FormData(form)));
          modal.close();
          if(this.isConnected) this.load();
        } catch (err) {error.textContent=err.message;}
        finally {save.disabled=cancel.disabled=false;}
      };
      modal.oncancel=e=>{if (save.disabled) e.preventDefault();};
      modal.onclose=()=>modal.remove();
      modal.append(form);
      this.append(modal);
      modal.showModal();
    }
    removeAsset(a) {
      this.dialog('删除 VPS 资产',div('', '确认从台账删除「'+a.name+'」？关联的服务器和节点将保留。'),
        '删除',()=>this.request('/vps/drop',{id:a.id}));
    }
    rates(rates) {
      const fields=div('xo-fields');
      for(const name of ['USD','JPY']){
        const label='1 '+name+' 折合人民币';
        const field=input('number',label);
        Object.assign(field,{name,required:true,step:'any',min:0.000001,max:1000,value:rates[name]});
        fields.append(el('label','xo-stack',label,field));
      }
      this.dialog('设置折算汇率',fields,'保存',data=>this.request('/vps/rates',data));
    }
    editAsset(a,machines) {
      const fields=div('xo-fields');
      const options={'':'暂不关联'};
      for(const m of machines) options[m.id]=m.name+' (#'+m.id+')';
      const definitions=[
        ['name','名称 *'],['provider','供应商 *'],['region','地区 *'],['product','产品'],
        ['machine_id','关联服务器',options],['purpose','用途'],['ip','公网 IP'],['ssh_port','SSH 端口','number',1,65535],
        ['cpu','CPU'],['ram','内存'],['disk','硬盘'],['bandwidth','带宽'],
        ['price_amount','账期价格','number',0,null,0.01],['price_currency','币种',{USD:'美元',JPY:'日元',CNY:'人民币'}],
        ['billing_cycle','计费周期',cycles],['status','状态',status],
        ['purchased_at','购买时间','datetime-local'],['expires_at','到期时间','datetime-local'],
        ['traffic_quota_gb','月流量额度 (GB)','number',0],['traffic_used_gb','已用流量 (GB)','number',0,null,0.01],
        ['traffic_reset_day','每月重置日','number',1,31],['auto_renew','已开通自动续费','checkbox'],
        ['panel_url','商家面板地址','url'],['notes','备注（请勿填写凭据）','textarea'],
      ];
      for (const [name,label,type='text',min,max,step] of definitions) {
        const field=typeof type==='object'?select(type,label):type==='textarea'?el('textarea','xo-field'):input(type,label);
        field.name=name;
        field.required=label.endsWith('*');
        if(min!=null) field.min=min;
        if(max!=null) field.max=max;
        if(step) field.step=step;
        if(type==='checkbox') field.checked=!!a[name];
        else if(type==='datetime-local'){
          field.step=1;
          if (a[name]) {
            const d=new Date(a[name]*1000);
            field.value=new Date(d.getTime()-d.getTimezoneOffset()*60000).toISOString().slice(0,19);
          }
        } else if(a[name]!=null) field.value=a[name];
        else if(name==='machine_id') field.value='';
        fields.append(el('label',type==='checkbox'?'xo-actions':'xo-stack',label,field));
      }
      this.dialog(a.id?'编辑 VPS':'添加 VPS',fields,'保存',data=>{
        data.auto_renew=Number(!!data.auto_renew);
        for (const key of ['purchased_at','expires_at']) data[key]=data[key]?Math.floor(Date.parse(data[key])/1000):null;
        return this.request('/vps/save',{...data,id:a.id});
      });
    }
  }
  customElements.define('xboard-operations', Operations);
})();
