// Legacy admin operations. All API content is inserted as text or validated attributes.
(() => {
  'use strict';
  if (!window.customElements || customElements.get('xboard-operations')) return;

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
  const paths = {operations:'/user/operations', analytics:'/analytics/overview', risk:'/risk/traffic', trend: '/server/trend/overview', vps: '/vps/fetch', alerts: '/alert/fetch', banner: '/alert/fetch'};
  const sections = {operations:'用户时间线与批量管理', analytics:'经营分析', risk:'异常使用分析', trend: '节点趋势', vps: 'VPS 资产', alerts: '告警中心'};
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

  const price = v => '¥' + (Number(v || 0) / 100).toFixed(2);
  const percent = v => v == null ? '—' : num(v) + '%';
  const query = params => '?' + new URLSearchParams(Object.entries(params).filter(([,v])=>v!=='' && v!=null));
  const dateKey = (offset = 0) => {
    const d = new Date();
    d.setDate(d.getDate()+offset);
    return [d.getFullYear(),String(d.getMonth()+1).padStart(2,'0'),String(d.getDate()).padStart(2,'0')].join('-');
  };
  const table = (cols, rows) => rows.length ? div('xo-scroll',
    el('table','',el('thead','',el('tr','',...cols.map(t=>el('th','',t)))),
       el('tbody','',...rows.map(cells=>el('tr','',...cells.map(c=>el('td','',c ?? '—'))))))) : hint('这个范围内暂无记录。');
  function tabs(choices, active, change) {
    return div('xo-actions',...Object.entries(choices).map(([value,text]) =>
      button(text,()=>change(value),value===active?'primary':'')));
  }
  function check(label, checked=false) {
    const field = input('checkbox', label);
    field.checked = checked;
    return [el('label','xo-actions',field,label),field];
  }
  const detailLink = user => link(user.email || '#'+user.id,'user/operations?id='+user.id);
  const named = (field, label) => el('label','xo-stack',hint(label),field);

  class Operations extends HTMLElement {
    connectedCallback() {
      this.page = this.getAttribute('page');
      if (!paths[this.page]) return;
      this.life = new AbortController();
      this.busy = false;
      this.filter = {};
      const args = new URLSearchParams(location.hash.split('?')[1] || '');
      if (this.page === 'operations') {
        if (args.get('id')) {
          this.filter.q = args.get('id');
          this.openUser = Number(this.filter.q);
        }
        if (args.get('expires')) this.filter.expires = args.get('expires');
      }
      this.range = {start_date:dateKey(-29),end_date:dateKey()};
      this.tab = this.page === 'risk' ? 'traffic' : 'overview';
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
      const lifetime = this.life.signal;
      const controller = new AbortController();
      const stop = () => controller.abort();
      lifetime.addEventListener('abort', stop, {once: true});
      // Time out reads only. A write might still be processing on the server.
      const timer = body ? null : setTimeout(stop, 30000);
      try {
        const res = await fetch('/api/v2/' + window.settings.secure_path + path, {
          signal: controller.signal, method: body ? 'POST' : 'GET', headers,
          cache: 'no-store', body: body ? JSON.stringify(body) : undefined,
        });
        if (res.status === 401 || res.status === 403) throw Error('请重新登录后台并确认管理员权限。');
        if (res.status === 404) throw Error('找不到功能接口，请检查后台和接口是否为同一版本。');
        const payload = await res.json().catch(() => null);
        if (!payload) throw Error('接口未返回有效数据（HTTP ' + res.status + '），请检查反向代理和服务状态。');
        if (!res.ok || ['fail', 'failed', 'error', false].includes(payload.status) || payload.success === false || payload.ok === false) {
          throw Error(Object.values(payload.errors || {}).flat()[0] || payload.message || '操作失败（HTTP ' + res.status + '）');
        }
        if (body && (payload.data === false || payload.data == null || payload.data?.success === false || payload.data?.ok === false)) {
          throw Error('未能确认保存结果，请刷新后核对');
        }
        return payload.data;
      } catch (err) {
        if (!body && !lifetime.aborted && controller.signal.aborted) throw Error('读取超时，请稍后重试。');
        throw err;
      } finally {
        clearTimeout(timer);
        lifetime.removeEventListener('abort', stop);
      }
    }
    async load(silent = false) {
      if (this.busy) return;
      this.busy = true;
      const lifetime = this.life;
      const banner = this.page === 'banner';
      const title = () => el('h1', 'xo-title', sections[this.page]);
      if (!silent && !banner) this.replaceChildren(title(), hint('正在读取…'));
      try {
        let path = paths[this.page];
        if (this.page === 'operations') path += query(this.filter);
        if (this.page === 'risk') path = '/risk/'+this.tab+query(this.filter);
        if (this.page === 'analytics') {
          const options = {overview:this.range, funnel:this.range, retention:{},
            monthly:{year:this.year||dateKey().slice(0,4)}, churn:{current:this.current||1,days:this.days||30,pageSize:30}};
          path = '/analytics/'+this.tab+query(options[this.tab]);
        }
        const data = await this.request(path);
        if (!this.isConnected || lifetime !== this.life) return;
        if (banner) {
          this.hidden = !data.length;
          this.replaceChildren(...(data.length ? [div('xo-banner', tag(data.length + ' 项提醒', data[0].level),
            el('span', '', data.slice(0, 3).map(x => x.title).join(' · ')), link('查看告警 →', 'server/alerts'))] : []));
          return;
        }
        const action = button('刷新', () => this.load());
        const head = row(title(), div('xo-actions', action));
        this.replaceChildren(head);
        if (this.message) this.notice(this.message);
        this[this.page](data, head.lastChild);
      } catch (err) {
        if (this.isConnected && lifetime === this.life && err.name !== 'AbortError') {
          if (banner) this.hidden = true;
          else {
            const actions = row(hint(err.message), button('重试', () => this.load()));
            if (this.page === 'risk' || this.page === 'analytics') {
              actions.append(button('返回首页', () => {
                this.tab = this.page === 'risk' ? 'traffic' : 'overview';
                this.range = {start_date:dateKey(-29),end_date:dateKey()};
                this.load();
              }));
            }
            actions.setAttribute('role', 'alert');
            this.replaceChildren(title(), actions);
          }
        }
      } finally {if (lifetime === this.life) this.busy = false;}
    }

    alerts(alerts) {
      this.append(hint('定时任务、队列、流量配额、邮件、工单等告警每分钟刷新一次。'));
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
    analytics(data) {
      this.append(tabs({overview:'收入概览',funnel:'注册转化',monthly:'月度数据',retention:'续费日历与留存',churn:'到期未续'},this.tab,t=>{this.tab=t;this.load()}));
      const dates=['overview','funnel'].includes(this.tab);
      if(dates) {
        const start=input('date','开始日期'),end=input('date','结束日期');
        start.value=this.range.start_date;end.value=this.range.end_date;
        this.append(div('xo-actions',start,'至',end,button('查询',()=>{
          if(!start.value||!end.value||start.value>end.value||end.valueAsNumber-start.valueAsNumber>366*86400000) {
            this.notice('请选择不超过一年的正确日期范围。');return;
          }
          this.range={start_date:start.value,end_date:end.value};this.load();
        })));
      }
      this.append(hint('按站点时区和订单创建时间统计。计入金额大于零的开通中、已完成和已折抵订单，排除零元单和通道手续费。续费统计含 3 天宽限期。'));
      if(this.tab==='overview'){
        const {current:c,previous:p}=data;
        this.append(div('xo-stats',kpi('订单收入',price(c.income),'上期 '+price(p.income)),
          kpi('付费人数',num(c.paying_users),c.order_count+' 笔订单 · 人均 '+price(c.arpu)),
          kpi('注册转化率',percent(c.conversion_rate),c.converted+' / '+c.registered+' 人'),
          kpi('续费率',percent(c.renewal_rate),'续费 '+c.renewed+' · 流失 '+c.churned)),
          box(row(el('strong','','日收入'),hint('佣金 '+price(c.commission)+' · 佣金占比 '+percent(c.commission_rate))),
            chart(data.daily.map(x=>x.new+x.renew+x.upgrade+x.reset),'订单收入',price,i=>data.daily[i]?.date.slice(5)||'')),
          div('xo-charts',...[[data.by_plan,'套餐'],[data.by_payment,'支付方式']].map(([items,col])=>box(
            table([col,'订单','金额'],items.map(x=>[x.name,x.count,price(x.amount)]))))),
          box(el('strong','','收入构成'), table(['日期','新购','续费','换购','重置'],[...data.daily].reverse().map(d=>[d.date,...[d.new,d.renew,d.upgrade,d.reset].map(price)]))));
      } else if(this.tab==='monthly'){
        const year=input('number','年份');year.min=2015;year.max=2100;year.value=this.year||dateKey().slice(0,4);
        this.append(div('xo-actions',year,button('查询',()=>{if(year.reportValidity()&&year.value){this.year=year.value;this.load()}})),
          box(table(['月份','注册','首付人数','付费人数','订单','收入','续费','优惠','余额','佣金','收入减佣金'],data.map(d=>[d.month,d.registered,d.first_payers,d.paying_users,d.orders,...[d.income,d.renew,d.discount,d.balance,d.commission,d.net].map(price)]))));
      } else if(this.tab==='funnel'){
        const {groups:g}=data;
        this.append(box(el('strong','','注册到首付中位时间 '+(data.median_days_to_first==null?'—':data.median_days_to_first+' 天')),
          hint('首日付费占比 '+percent(data.same_day_share)),
          table(['来源','注册','已付费','7 天内付费','复购'],[['全部',g.all],['邀请',g.invite],['自然注册',g.organic]].map(([k,d])=>[k,d.registered,d.paid,d.paid_7d,d.repeat]))),
          box(table(['注册日','注册人数','已付费人数'],[...data.daily].reverse().map(d=>[d.date,d.registered,d.converted]))));
      } else if(this.tab==='retention'){
        const c=data.calendar;
        this.append(box(row(el('strong','','未来 30 天到期日历'),hint('7 天内到期 '+c.within_7+' 人 · 已开启到期提醒 '+c.within_7_remind+' 人')),
          div('xo-calendar',...c.days.map(d=>{
            const cell=link('', 'user/operations?expires='+d.date);
            cell.append(hint(d.date.slice(5)),el('strong','',d.count+' 人'));return cell;
          }))),
          box(el('strong','','按首付月份统计留存'),hint('按付费订单周期推算，未到观察时间的分组显示为横线。'),
            table(['首付月份','人数','1 个月','2 个月','3 个月','6 个月'],data.cohorts.map(d=>[d.month,d.users,...[1,2,3,6].map(k=>percent(d.rates[k]))]))));
      } else {
        const days=select({7:'最近 7 天',30:'最近 30 天',90:'最近 90 天',365:'最近一年'},'到期范围');
        days.value=String(this.days||30);days.onchange=()=>{this.current=1;this.days=days.value;this.load()};
        const go=n=>{this.current=n;this.load()};
        const page=this.current||1;
        this.append(row(days,hint('曾付费且尚未续费，共 '+data.total+' 人')),
          box(table(['用户','套餐','到期日','付费次数','累计付费','最后付费订单'],data.data.map(u=>[detailLink(u),u.plan_name,day(u.expired_at),u.paid_count,price(u.total_paid),day(u.last_paid_at)]))),
          div('xo-actions',page>1?button('上一页',()=>go(page-1)):null,hint('第 '+page+' 页'),page*30<data.total?button('下一页',()=>go(page+1)):null));
      }
    }
    risk(data) {
      this.append(tabs({traffic:'流量突增',shared:'并发 IP',invite:'邀请异常','register-ip':'集中注册'},this.tab,t=>{this.tab=t;this.filter={};this.load()}),
        hint('这里只列出复核线索，不会自动封禁。多人共用出口、设备切换或刚开始使用套餐都可能触发提示。点击邮箱查看用户时间线。'));
      const rows=box(),control=div('xo-actions');
      let columns,render;
      if(this.tab==='traffic'){
        const date=input('date','统计日'),gb=input('number','最低 GB'),ratio=input('number','倍数');
        date.value=this.filter.date||dateKey();gb.value=this.filter.min_gb||20;ratio.value=this.filter.ratio||3;
        gb.min=ratio.min=1;gb.max=100000;ratio.max=1000;gb.step=ratio.step='any';
        control.append(named(date,'统计日'),named(gb,'最低 GB'),named(ratio,'相对前 7 天日均的倍数'),button('查询',()=>{
          if(gb.reportValidity()&&ratio.reportValidity()&&date.value&&gb.value&&ratio.value){
            this.filter={date:date.value,min_gb:gb.value,ratio:ratio.value};this.load();
          }
        }));
        columns=['用户','套餐','当日用量','前 7 天日均','倍数','累计用量 / 额度'];
        render=d=>[detailLink(d),d.plan_name,bytes(d.day_usage),bytes(d.avg_7d),d.ratio==null?'此前未用':num(d.ratio)+'×',bytes(d.used)+' / '+bytes(d.transfer_enable)];
      } else {
        const shared=this.tab==='shared';
        const days=select(shared?{1:'今天',3:'最近 3 天',7:'最近 7 天'}:{7:'最近 7 天',30:'最近 30 天',90:'最近 90 天',365:'最近一年'},'统计范围');
        days.value=String(this.filter.days||(shared?7:this.tab==='invite'?90:30));
        days.onchange=()=>{this.filter={days:days.value};this.load()};
        control.append(days);
        if(shared){
          control.append(hint('峰值超过设备限制时列出。未设限制按 3 个 IP 判断。记录保留 8 天。'));
          columns=['用户','套餐','峰值','阈值','超限天数','不同网段','峰值日期'];
          render=d=>[detailLink(d),d.plan_name,d.peak,d.threshold,d.over_days,d.subnets,d.peak_date];
        } else if(this.tab==='invite'){
          control.append(hint('统计邀请 3 人及以上的账号。注册 IP 仅在启用后新注册时记录。'));
          columns=['邀请人','已邀请','已付费','同 IP 最多','与邀请人同 IP','佣金','线索'];
          render=d=>[detailLink(d),d.invitees,d.paid_invitees,d.same_ip_max,d.same_as_inviter,price(d.commission),
            d.flags.map(k=>({same_ip:'相同 IP',inviter_ip:'与邀请人同 IP',no_pay:'低转化'})[k]).join(' · ')||'—'];
        } else {
          control.append(hint('同 IP 至少注册 3 人，最多展示 200 组。'));
          columns=['注册 IP','注册','已付费','被邀请','已封禁','最近注册','账号（最多 50 人）'];
          render=d=>[d.ip,d.count,d.paid,d.invited,d.banned,day(d.last_at),div('xo-stack',...d.users.map(detailLink))];
        }
      }
      const draw=page=>rows.replaceChildren(row(hint('共 '+data.length+' 条线索'),div('xo-actions',
        page>0?button('上一页',()=>draw(page-1)):null,(page+1)*40<data.length?button('下一页',()=>draw(page+1)):null)),
        table(columns,data.slice(page*40,(page+1)*40).map(render)));
      this.append(control,rows);draw(0);
    }
    operations({items, total, pages, plans, reminders}, actions) {
      actions.prepend(button('到期提醒'+(reminders.enabled?' · 已启用':''),()=>this.reminders(reminders)));
      const [search,expires] = [input('search','邮箱或用户 ID'),input('date','到期日期')];
      search.placeholder='邮箱或用户 ID';
      const planChoices=Object.fromEntries(plans.map(p=>[p.id,p.name]));
      const plan=select({'':'全部套餐',...planChoices}, '选择套餐');
      const state=select({'':'全部状态',active:'有效',expired:'过期',banned:'封禁'},'用户状态');
      for(const [key, field] of Object.entries({q:search,expires,plan,state})) field.value=this.filter[key]||'';
      const filter=()=>{this.filter={q:search.value.trim(),plan:plan.value,state:state.value,expires:expires.value};this.load()};
      search.onkeydown=e=>{if(e.key==='Enter')filter()};
      this.append(div('xo-actions',search,plan,state,named(expires,'即将到期日'),button('筛选',filter,'primary'),
        button('清空',()=>{this.filter={};this.load()})));
      const selected=new Set();
      const [allLabel,all]=check('本页');
      const checks=[];
      const [scope,summary]=[select({selected:'选中用户',filtered:'全部筛选结果',all:'全部普通用户'},'操作范围'),hint('')];
      const sync=()=>{
        summary.textContent='共 '+total+' 人 · 已选 '+selected.size+' 人';
        all.checked=checks.length>0 && checks.every(c=>c.checked);
        all.indeterminate=selected.size>0&&!all.checked;
      };
      all.onchange=()=>{for(const c of checks){c.checked=all.checked;c.onchange()}};
      const rows=items.map(u=>{
        const c=input('checkbox','选择 '+u.email);
        c.disabled=!!(u.is_admin||u.is_staff);
        if(!c.disabled) checks.push(c);
        c.onchange=()=>{if(c.checked) selected.add(u.id);else selected.delete(u.id);sync()};
        if(u.id===this.openUser) { this.openUser=null;queueMicrotask(()=>this.timeline(u)) }
        return [c,div('xo-stack',button('时间线',()=>this.timeline(u)),hint('#'+u.id)),link(u.email,'user/manage?email='+encodeURIComponent(u.email)),
          u.plan?.name || '—',u.banned?tag('已封禁','danger'):(!u.expired_at?'—':day(u.expired_at)),bytes(Number(u.u)+Number(u.d))+' / '+bytes(u.transfer_enable)];
      });
      sync();
      const page=Number(this.filter.page||1);
      const go=p=>{this.filter.page=p;this.load()};
      const options=div('xo-actions',scope,button('批量管理',()=>this.batch(scope.value,[...selected],planChoices),'primary'));
      this.append(row(summary,options),box(table([allLabel,'用户','邮箱','套餐','到期日','用量 / 额度'],rows)),
        row(hint('管理员和员工不参与批量修改。'),div('xo-actions',page>1?button('上一页',()=>go(page-1)):null,hint(page+' / '+pages),page<pages?button('下一页',()=>go(page+1)):null)));
    }
    async timeline(user) {
      if(!this.isConnected) return;
      const content=div('xo-stack',hint('读取中…'));
      const dialog=el('dialog','xo-modal',row(el('h2','xo-title','用户时间线'),button('关闭',()=>dialog.close())),
        el('strong','',user.email),content);
      dialog.setAttribute('aria-label','用户时间线');
      this.modal=dialog;
      dialog.onclose=()=>dialog.remove();
      this.append(dialog);
      dialog.showModal();
      try {
        const events=await this.request('/user/timeline?id='+user.id);
        const labels={all:'全部',order:'订单',ticket:'工单',admin:'后台操作',other:'其他'};
        const draw=kind=>{
          content.replaceChildren(tabs(labels,kind,draw),hint('每类最多 100 条，合并后按时间显示最近 200 条。'));
          const list=events.filter(e=>kind==='all'||kind===e.type||(kind==='other'&&!['admin','order','ticket'].includes(e.type)));
          if(!list.length)content.append(hint('暂无记录。'));
          for(const e of list) {
            const entry=div('xo-event',hint(new Date(e.at*1000).toLocaleString('zh-CN')),
              el('strong','',e.title),e.detail?hint(e.detail):null);
            if(e.ref) {
              const ticket=e.type==='ticket';
              const target=link((ticket?'工单号 ':'订单号 ')+e.ref+' →',
                (ticket?'user/ticket?id=':'finance/order?trade_no=')+encodeURIComponent(e.ref));
              target.addEventListener('click',()=>this.modal?.close());
              entry.append(target);
            }
            content.append(entry);
          }
        };
        draw('all');
      } catch(err) {content.replaceChildren(hint(err.message))}
    }
    batch(scope, ids, plans) {
      if(scope==='selected'&&!ids.length){this.notice('请先选择要修改的用户。');return}
      const {page,...filters}=this.filter;
      if(scope==='filtered'&&!Object.values(filters).some(Boolean)){this.notice('请先应用筛选条件。');return}
      const action=select({extend:'延长有效期',add_traffic:'增加流量额度',set_plan:'更换套餐和权限组',unban:'解除封禁'},'批量操作');
      const fields=div('xo-stack'),info=div('xo-stack');
      const content=div('xo-stack',hint(({selected:'选中 '+ids.length+' 人',filtered:'当前筛选条件的所有页面',all:'全站普通用户'})[scope]+' · 排除管理员和员工'),action,fields,info);
      const days=input('number','延长天数'),gb=input('number','增加流量'),plan=select(plans,'套餐');
      const [expiredLabel,expired]=check('包含已过期用户，从当前时间延长');
      days.min=1;days.max=3650;days.value=7;gb.min=0.01;gb.step=0.01;gb.value=10;
      const draw=()=>{
        fields.replaceChildren(...({
          extend:[named(days,'天数'),expiredLabel,hint('没有到期日期的用户不会修改。')],
          add_traffic:[named(gb,'增加额度（GB）'),hint('只增加当前额度，不清零已用流量。')],
          set_plan:[named(plan,'目标套餐'),hint('同步变更节点权限组，保留原到期时间、流量额度及限速。')],
          unban:[hint('仅更新已封禁用户。')]
        })[action.value]);
      };
      action.onchange=draw;draw();
      let confirmation;
      this.dialog('批量管理',content,'预览影响人数',async()=>{
        const params={scope,action:action.value,...(scope==='selected'?{user_ids:ids}:scope==='filtered'?filters:{}),
          ...({extend:{days:days.value,include_expired:expired.checked},add_traffic:{traffic_gb:gb.value},set_plan:{plan_id:plan.value},unban:{}})[action.value]};
        const result=await this.request('/user/batchUpdate',{...params,confirmation});
        if(!confirmation){
          confirmation=result.matched?result.confirmation:null;
          info.replaceChildren(el('strong','', '将修改 '+result.matched+' 人'),hint('请核对范围和参数。预览有效期为 5 分钟。'));
          submit.textContent=confirmation?'确认修改 '+result.matched+' 人':'重新预览';
          return false;
        }
        if (!Number.isInteger(result.updated) || !Number.isInteger(result.matched) || result.updated < 0 || result.updated > result.matched) {
          throw Error('无法确认实际更新人数，请刷新后核对，避免重复执行');
        }
        this.notice('已更新 '+result.updated+' 人');
      });
      const submit=this.modal.querySelector('button.primary');
      content.oninput=()=>{confirmation=null;info.replaceChildren();submit.textContent='预览影响人数'};
    }
    notice(message) {
      this.message=message;
      if(!this.modal?.open) {
        this.querySelector('.xo-feedback')?.remove();
        this.prepend(div('xo-box xo-feedback',message));
        this.message='';
      }
    }
    reminders(settings) {
      const [enabledLabel,enabled]=check('启用每小时 Telegram 到期提醒',settings.enabled);
      const days=input('number','提前天数');
      days.value=settings.days;days.required=true;days.min=0;days.max=30;
      const feedback=hint('');
      const payload=()=>({days:days.value,enabled:enabled.checked});
      const preview=button('预览待提醒人数',async()=>{
        try{
          const result=await this.request('/user/reminders',{...payload(),preview:true});
          feedback.textContent='提前提醒 '+result.advance+' 人，最后 24 小时 '+result.today+' 人。';
        }catch(err){feedback.textContent=err.message}
      });
      this.dialog('到期提醒',div('xo-stack',enabledLabel,named(days,'提前天数（0–30）'),
        hint('已绑定 Telegram 且开启到期提醒的用户，每个到期周期分两阶段各提醒一次。设为 0 或 1 时仅在最后 24 小时提醒。原邮件提醒保持不变。'),
        !settings.available?tag('请先配置 Telegram 机器人','warning'):null,preview,feedback),'保存',
        ()=>this.request('/user/reminders',{...payload(),preview:false}));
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
          if (await submit(Object.fromEntries(new FormData(form))) === false) return;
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
