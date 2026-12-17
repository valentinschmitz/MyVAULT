(() => {
  const toggle=document.querySelector('#menuToggle'), sidebar=document.querySelector('#sidebar');
  toggle?.addEventListener('click',()=>sidebar?.classList.toggle('open'));
  const shell=document.querySelector('.shell'),collapse=document.querySelector('#sidebarCollapse');
  try{if(localStorage.getItem('myvault-sidebar-collapsed')==='1')shell?.classList.add('sidebar-collapsed')}catch{}
  collapse?.addEventListener('click',()=>{const collapsed=shell?.classList.toggle('sidebar-collapsed')||false;collapse.setAttribute('aria-label',collapsed?'Agrandir le menu':'Réduire le menu');collapse.title=collapsed?'Agrandir le menu':'Réduire le menu';try{localStorage.setItem('myvault-sidebar-collapsed',collapsed?'1':'0')}catch{}});
  document.querySelectorAll('[data-modal]').forEach(button=>button.addEventListener('click',()=>document.getElementById(button.dataset.modal)?.showModal()));
  document.querySelectorAll('[data-close]').forEach(button=>button.addEventListener('click',()=>button.closest('dialog')?.close()));
  document.querySelectorAll('[data-confirm]').forEach(button=>button.addEventListener('click',event=>{if(!window.confirm(button.dataset.confirm))event.preventDefault()}));
  document.querySelectorAll('input[type=file]').forEach(input=>input.addEventListener('change',()=>{const text=input.closest('.file-picker')?.parentElement?.querySelector('.muted');if(text&&input.files?.[0])text.textContent=input.files[0].name}));
  const period=document.querySelector('#periodSelect'), dates=document.querySelector('.custom-dates');
  period?.addEventListener('change',()=>{if(dates)dates.hidden=period.value!=='custom'});
  document.querySelectorAll('[data-chart]').forEach(el=>{
    const rows=JSON.parse(el.dataset.series||'[]');
    const money=value=>`${Number(value||0).toLocaleString('fr-FR',{minimumFractionDigits:2,maximumFractionDigits:2})} €`;
    if(el.dataset.chart==='bars'){
      const max=Math.max(1,...rows.flatMap(r=>[Number(r.income),Number(r.expenses)]));
      rows.forEach(row=>{const group=document.createElement('div');group.className='bar-group';[['income',''],['expenses','expense']].forEach(([key,cls])=>{const bar=document.createElement('i');bar.className='bar '+cls;const value=Number(row[key]||0);bar.style.height=`${Math.max(1,value/max*90)}%`;bar.dataset.value=`${value.toLocaleString('fr-FR',{minimumFractionDigits:2})} €`;group.append(bar)});const label=document.createElement('small');label.className='bar-label';label.textContent=String(row.label||'').slice(-5);group.append(label);el.append(group)});
    }else if(el.dataset.chart==='values'){
      const max=Math.max(1,...rows.map(r=>Number(r.value))); rows.forEach(row=>{const group=document.createElement('div');group.className='bar-group';const bar=document.createElement('i');bar.className='bar';bar.style.height=`${Math.max(1,Number(row.value)/max*90)}%`;bar.dataset.value=money(row.value);group.append(bar);const label=document.createElement('small');label.className='bar-label';label.textContent=row.name;group.append(label);el.append(group)});
    }else if(el.dataset.chart==='asset-compare'){
      const max=Math.max(1,...rows.flatMap(row=>[Number(row.invested),Number(row.value)]));
      rows.forEach(row=>{const group=document.createElement('div');group.className='bar-group';[['invested','invested','Coût'],['value','estimated','Estimé']].forEach(([key,cls,labelText])=>{const bar=document.createElement('i');bar.className=`bar ${cls}`;bar.style.height=`${Math.max(1,Number(row[key]||0)/max*90)}%`;bar.dataset.value=`${row.name} · ${labelText} : ${money(row[key])} · Écart : ${money(row.gain)}`;group.append(bar)});const label=document.createElement('small');label.className='bar-label';label.textContent=row.name;group.append(label);el.append(group)});
    }else if(el.dataset.chart==='balance'){
      const max=Math.max(1,...rows.map(row=>Math.abs(Number(row.balance))));
      rows.forEach(row=>{const value=Number(row.balance);const group=document.createElement('div');group.className='bar-group';const bar=document.createElement('i');bar.className=`bar ${value<0?'expense':''}`;bar.style.height=`${Math.max(1,Math.abs(value)/max*90)}%`;bar.dataset.value=`Solde cumulé : ${money(value)}`;group.append(bar);const label=document.createElement('small');label.className='bar-label';label.textContent=String(row.label||'').slice(-5);group.append(label);el.append(group)});
    }else if(el.dataset.chart==='stock'){
      const max=Math.max(1,...rows.flatMap(r=>[Number(r.entries),Number(r.exits)]));rows.forEach(row=>{const group=document.createElement('div');group.className='bar-group';[['entries',''],['exits','expense']].forEach(([key,cls])=>{const bar=document.createElement('i');bar.className='bar '+cls;const value=Number(row[key]||0);bar.style.height=`${Math.max(1,value/max*90)}%`;bar.dataset.value=`${value.toLocaleString('fr-FR')} unité(s)`;group.append(bar)});const label=document.createElement('small');label.className='bar-label';label.textContent=String(row.label||'').slice(-5);group.append(label);el.append(group)});
    }
  });
})();
