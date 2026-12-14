"use client";

import { useEffect, useRef, useState } from "react";

const qty = (value) => new Intl.NumberFormat("id-ID", {maximumFractionDigits:3}).format(value/1000);
const date = (value, options = {day:"numeric",month:"short",year:"numeric"}) => new Intl.DateTimeFormat("id-ID", {...options,timeZone:"Asia/Jakarta"}).format(new Date(`${value}T00:00:00+07:00`));

export default function InventoryTrend({ itemId, branch, api }) {
  const [info, setInfo] = useState(null);
  const [error, setError] = useState("");
  const [revision, setRevision] = useState(0);
  useEffect(() => {
    const controller = new AbortController();
    let pending = false;
    async function load() {
      if (pending || controller.signal.aborted || document.hidden) return;
      pending = true;
      try {
        const result = await api(`inventory/items/${itemId}/trend?branch=${branch}`,undefined,controller.signal);
        setInfo(result); setError("");
      } catch (e) {
        if (e.name !== "AbortError") { setError(e.message); setInfo(null); }
      } finally { pending = false; }
    }
    load();
    const interval = setInterval(load,5000);
    return () => {controller.abort(); clearInterval(interval);};
  }, [api,itemId,branch,revision]);
  if (error) return <div className="form-stack"><p className="form-error" role="alert">{error}</p><button onClick={() => {setError("");setRevision((value)=>value+1);}}>Coba lagi</button></div>;
  if (!info) return <p role="status">Memuat grafik pergerakan stok…</p>;
  return <div className="inventory-trend">
    <div className="inventory-trend-heading"><div><h3>{info.item.name}</h3><p>{date(info.from)} – {date(info.to)} · 30 hari terakhir (WIB)</p></div><small>Diperbarui setiap 5 detik</small></div>
    <div className="inventory-trend-stats">
      {[["Saldo awal",info.opening_milli],["Masuk 30 hari",info.in_milli],["Keluar 30 hari",info.out_milli],["Saldo saat ini",info.balance_milli]].map(([label,value]) => <div key={label}><span>{label}</span><strong>{qty(value)} <small>{info.item.unit}</small></strong></div>)}
    </div>
    <StockChart days={info.days} unit={info.item.unit}/>
    {!info.in_milli && !info.out_milli && <p className="hint">Belum ada pergerakan stok pada 30 hari terakhir. Garis menunjukkan saldo yang tetap.</p>}
    <p className="inventory-trend-note">Garis menunjukkan saldo akhir setiap hari. Saldo awal mencakup stok sebelum {date(info.from)}. Hari tanpa transaksi tetap ditampilkan.</p>
    <details className="inventory-trend-data"><summary>Lihat data harian (30 tanggal)</summary><div className="table-wrap"><table><thead><tr><th>Tanggal</th><th>Masuk</th><th>Keluar</th><th>Saldo akhir ({info.item.unit})</th></tr></thead><tbody>{info.days.map((day) => <tr key={day.day}><td>{date(day.day)}</td><td>{qty(day.in_milli)}</td><td>{qty(day.out_milli)}</td><td>{qty(day.balance_milli)}</td></tr>)}</tbody></table></div></details>
  </div>;
}

function StockChart({ days, unit }) {
  const frame = useRef(null);
  const [width, setWidth] = useState(840);
  const [selected, setSelected] = useState(null);
  useEffect(() => {
    const observer = new ResizeObserver(([entry]) => setWidth(Math.max(250,Math.round(entry.contentRect.width))));
    observer.observe(frame.current);
    return () => observer.disconnect();
  },[]);
  const selectedIndex = Math.max(0,selected && days.some((day) => day.day === selected) ? days.findIndex((day)=>day.day===selected) : days.length-1);
  const picked = days[selectedIndex];
  const left = width < 500 ? 58 : 76, right = width-20, top = 20, bottom = 244;
  const minimum = Math.min(0,...days.map((day)=>day.balance_milli));
  const maximum = Math.max(0,...days.map((day)=>day.balance_milli)) || 1000;
  const rough = (maximum-minimum)/4;
  const magnitude = 10**Math.floor(Math.log10(rough));
  const step = Math.max(1,([1,2,5,10].find((number)=>number*magnitude>=rough) || 10)*magnitude);
  const low = Math.floor(minimum/step)*step, high = Math.ceil(maximum/step)*step;
  const x = (index) => left+index*(right-left)/(days.length-1);
  const y = (balance) => bottom-(balance-low)*(bottom-top)/(high-low);
  const line = days.map((day,index)=>`${index ? "L" : "M"}${x(index)},${y(day.balance_milli)}`).join(" ");
  const ticks = []; for (let value=low;value<=high;value+=step) ticks.push(value);
  const tickDates = width<500 ? [0,7,14,21,29] : [0,5,10,15,20,25,29];
  function pick(event) {
    const bounds = event.currentTarget.getBoundingClientRect();
    const position = (event.clientX-bounds.left)*width/bounds.width;
    const index = Math.max(0,Math.min(days.length-1,Math.round((position-left)*(days.length-1)/(right-left))));
    setSelected(days[index].day);
  }
  return <div className="inventory-chart" ref={frame}>
    <h3>Saldo akhir hari <small>({unit})</small></h3>
    <svg viewBox={`0 0 ${width} 294`} role="img" aria-label={`Grafik saldo stok ${date(days[0].day)} sampai ${date(days.at(-1).day)}, dalam ${unit}`} onPointerMove={pick} onClick={pick}>
      {ticks.map((value) => <g key={value}><line x1={left} x2={right} y1={y(value)} y2={y(value)} stroke="#e4dacc" strokeDasharray="3 5"/><text x={left-10} y={y(value)+4} textAnchor="end" fill="#786b5e" fontSize="12">{qty(value).length<=8 ? qty(value) : new Intl.NumberFormat("id-ID",{notation:"compact",maximumFractionDigits:1}).format(value/1000)}</text></g>)}
      <path d={`${line} L${right},${y(0)} L${left},${y(0)} Z`} fill="#af6b36" fillOpacity=".12"/>
      <path d={line} fill="none" stroke="#754108" strokeWidth="2.5" strokeLinejoin="round"/>
      {days.map((day,index)=><circle key={day.day} cx={x(index)} cy={y(day.balance_milli)} r="2.5" fill="#af6b36"/>)}
      <line x1={x(selectedIndex)} x2={x(selectedIndex)} y1={top} y2={bottom} stroke="#754108" strokeDasharray="4 4" opacity=".5"/>
      <circle cx={x(selectedIndex)} cy={y(picked.balance_milli)} r="5" fill="#754108" stroke="#f7f3eb" strokeWidth="2"/>
      {tickDates.map((index)=><text key={index} x={x(index)} y={bottom+25} textAnchor={index===0?"start":index===29?"end":"middle"} fontSize="12" fill="#786b5e">{date(days[index].day,{day:"numeric",month:"short"})}</text>)}
      <text x={(left+right)/2} y="289" textAnchor="middle" fontSize="12" fill="#786b5e">Tanggal</text>
    </svg>
    <label className="inventory-chart-selector">Tanggal pada grafik<input aria-label="Tanggal pada grafik stok" type="range" min="0" max={days.length-1} step="1" value={selectedIndex} onChange={(event)=>setSelected(days[Number(event.target.value)].day)}/></label>
    <div className="inventory-chart-day" aria-live="polite"><strong>{date(picked.day)}</strong><span>Masuk <b className="stock-in">+{qty(picked.in_milli)}</b></span><span>Keluar <b className="stock-out">−{qty(picked.out_milli)}</b></span><span>Saldo akhir <b>{qty(picked.balance_milli)} {unit}</b></span></div>
  </div>;
}
