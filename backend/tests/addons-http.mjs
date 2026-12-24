import assert from 'node:assert/strict';

export async function verifyAddOns({owner,kasir,cashier,sql}){
  const create=(name,duration,price,branch_id=1)=>owner('catalog',{action:'create',branch_id,kind:'service',name,duration,price,active:true});
  const base=(await create('HTTP Add On base treatment',60,100000)).id;
  const oil=(await create('HTTP Oil Add On',0,25000)).id;
  const pack=(await create('HTTP Pack Add On',0,10000)).id;
  const branchOnly=(await create('HTTP Other branch Add On',0,70000,2)).id;
  let state=await owner('state?branch=1&day=2026-11-26');const therapist=state.queue.find(person=>person.active && person.working);
  await owner('therapist-services',{branch_id:1,therapist_id:therapist.id,version:therapist.skills_version,service_ids:[...therapist.service_ids,base]});
  state=await owner('state?branch=1&day=2026-11-26');
  assert.ok(state.addons.some(item=>item.id===oil && item.duration===0));assert.ok(state.services.every(item=>item.duration>0));
  const selection={request_key:'http-addons-booking',branch_id:1,customer:'Add On customer',phone:'081299988877',service_id:base,therapist_id:therapist.id,planned:'2026-11-26T18:00',kind:'reservasi',addons:[{service_id:oil,quantity:1,unit_price:1}]};
  await kasir('bookings',{...selection,request_key:'http-addons-standalone',service_id:oil,addons:[]},400);
  await kasir('bookings',{...selection,request_key:'http-addons-other-branch',addons:[{service_id:branchOnly,quantity:1}]},409);
  const id=(await kasir('bookings',selection)).id;
  state=await kasir('state?branch=1&day=2026-11-26');let booking=state.bookings.find(item=>item.id===id);
  assert.equal(booking.price,125000);assert.equal(booking.base_price,100000);assert.equal(booking.addon_total,25000);assert.equal(booking.addons[0].unit_price,25000);assert.equal(booking.duration,60);assert.equal(booking.block_end,'2026-11-26T19:15:00');
  const offer=(await owner('catalog?branch=1')).items.find(item=>item.kind==='service' && item.id===oil);
  await owner('catalog',{...offer,action:'edit',branch_id:1,price:35000,active:true});
  sql("UPDATE cash SET closed_at='2026-11-26T10:00:00' WHERE branch_id=1 AND closed_at IS NULL");
  await owner('cash',{action:'open',branch_id:1,opening:0,closer_id:cashier.id});
  const payment={method:'tunai',tendered:140000,discount:5000,original_discount:0,addons:[{service_id:oil,quantity:1},{service_id:pack,quantity:2}],original_addons_version:booking.addons_version};
  await kasir(`bookings/${id}/pay`,{...payment,tendered:1},400);
  assert.equal((await kasir('state?branch=1&day=2026-11-26')).bookings.find(item=>item.id===id).price,125000);
  await kasir(`bookings/${id}/pay`,payment);await kasir(`bookings/${id}/pay`,payment);
  state=await kasir('state?branch=1&day=2026-11-26');booking=state.bookings.find(item=>item.id===id);
  assert.equal(booking.price,145000);assert.equal(booking.paid,140000);assert.equal(booking.addon_total,45000);assert.equal(booking.duration,60);assert.equal(booking.block_end,'2026-11-26T19:15:00');assert.equal(state.cash[0].calculated,140000);
  await kasir(`bookings/${id}/pay`,{...payment,addons:[]},409);
  const profile=await owner(`customers/${booking.customer_id}`);assert.equal(profile.visits[0].addons.length,2);assert.equal(profile.visits[0].total,140000);
  const csv=await owner('export?branch=1');assert.ok(csv.includes('HTTP Oil Add On x1 @25000'));assert.ok(csv.includes('HTTP Pack Add On x2 @10000'));
}
