"use client";
import { addonTotal } from "./addons.mjs";
const money=value=>new Intl.NumberFormat("id-ID",{style:"currency",currency:"IDR",maximumFractionDigits:0}).format(value||0);

export default function AddOnPicker({items=[],value=[],onChange,saved=[],disabled=false}){
  const options=new Map(items.filter(item=>item.active && item.price>0).map(item=>[item.id,{...item,service_id:item.id}]));
  for(const line of saved)if(!options.has(line.service_id))options.set(line.service_id,{...line,active:false});
  const selected=new Map(value.map(line=>[line.service_id,line]));
  const original=new Map(saved.map(line=>[line.service_id,line]));
  function toggle(item,checked){
    onChange(checked?[...value,original.get(item.service_id)||{service_id:item.service_id,name:item.name,unit_price:item.price,quantity:1}]:value.filter(line=>line.service_id!==item.service_id));
  }
  return <section className="addon-picker" aria-label="Pilihan Add On">
    <div><strong>Add On</strong><p className="muted">Tambahan jasa mengikuti terapis reservasi dan tidak menambah waktu treatment.</p></div>
    {!options.size && <p className="muted">Belum ada Add On. Tambahkan jasa dengan Durasi jasa “Add On” melalui Produk / Jasa.</p>}
    {[...options.values()].map(item=>{
      const line=selected.get(item.service_id),previous=original.get(item.service_id),available=Boolean(item.active && item.price>0);
      return <div className="addon-option" key={item.service_id}>
        <label className="check"><input type="checkbox" checked={Boolean(line)} disabled={disabled || (!available && !previous)} onChange={event=>toggle(item,event.target.checked)}/><span><strong>{item.name}</strong><small>{money(line?.unit_price ?? previous?.unit_price ?? item.price)}{!available && previous?" · harga tersimpan":""}{!available && !previous?" · tidak tersedia":""}</small></span></label>
        {line && <label className="addon-quantity">Jumlah<input aria-label={`Jumlah ${item.name}`} type="number" min="1" max={available?99:previous.quantity} step="1" required value={line.quantity} disabled={disabled} onChange={event=>onChange(value.map(entry=>entry.service_id===item.service_id?{...entry,quantity:Number(event.target.value)}:entry))}/></label>}
      </div>;
    })}
    {value.length>0 && <div className="summary-row"><span>Total Add On</span><strong>{money(addonTotal(value))}</strong></div>}
  </section>;
}
