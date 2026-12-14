import assert from 'node:assert/strict';

export async function verifyTherapistReassignment({ owner, kasir, ob, therapist, cashier, sql }) {
  sql(`INSERT INTO users(name,email,password,role,branch_id,active) VALUES
    ('Allocation Target','allocation-target@example.test','!no-login','terapis',1,1),
    ('Allocation Unqualified','allocation-unqualified@example.test','!no-login','terapis',1,1),
    ('Allocation Other','allocation-other@example.test','!no-login','terapis',2,1),
    ('Allocation Inactive','allocation-inactive@example.test','!no-login','terapis',1,0);
    INSERT INTO therapist_services(user_id,service_id) SELECT id,CASE WHEN name='Allocation Unqualified' THEN 6 ELSE 2 END FROM users WHERE name LIKE 'Allocation %';
    INSERT INTO bookings(request_key,branch_id,customer,service_id,service_name,duration,price,therapist_id,planned,block_end,room_end,kind,status,created_by,created_at)
    VALUES('allocation-main',1,'Allocation test',2,'Refleksi',60,130000,${therapist.id},'2026-11-24T11:00:00','2026-11-24T12:00:00','2026-11-24T12:00:00','walk-in','menunggu',1,'2026-11-24T10:30:00'),
    ('allocation-other-branch',2,'Allocation other',2,'Refleksi',60,130000,NULL,'2026-11-24T11:00:00','2026-11-24T12:00:00','2026-11-24T12:00:00','walk-in','menunggu',1,'2026-11-24T10:30:00')`);
  const people = (await owner('state?branch=1&day=2026-11-24')).people;
  const target = people.find(p => p.name === 'Allocation Target');
  const unqualified = people.find(p => p.name === 'Allocation Unqualified');
  const inactive = people.find(p => p.name === 'Allocation Inactive');
  const otherState = await owner('state?branch=2&day=2026-11-24');
  const other = otherState.people.find(p => p.name === 'Allocation Other');
  const crossBooking = otherState.bookings.find(p => p.request_key === 'allocation-other-branch');
  const read = async () => (await owner('state?branch=1&day=2026-11-24')).bookings.find(p => p.request_key === 'allocation-main');
  let current = await read();
  const payload = (booking,id) => ({ therapist_id:id, original_therapist_id:booking.therapist_id, original_status:booking.status });
  const path = `bookings/${current.id}/therapist`;
  await kasir(path,payload(current,cashier.id),400);
  await kasir(path,payload(current,inactive.id),400);
  await kasir(path,payload(current,other.id),400);
  await kasir(path,payload(current,unqualified.id),409);
  await ob(path,payload(current,target.id),403);
  await kasir(`bookings/${crossBooking.id}/therapist`,payload(crossBooking,target.id),403);
  const old = { ...current };
  current = (await kasir(path,payload(current,target.id))).booking;
  assert.equal(current.therapist_id,target.id); assert.equal(current.status,'menunggu');
  assert.equal(current.price,130000); assert.equal(current.planned,old.planned);
  await kasir(path,payload(old,therapist.id),409);
  current = (await kasir(path,payload(current,therapist.id))).booking;
  sql(`INSERT INTO bookings(request_key,branch_id,customer,service_id,service_name,duration,price,therapist_id,planned,block_end,room_end,kind,status,created_by,created_at)
    VALUES('allocation-conflict',1,'Conflict test',2,'Refleksi',60,130000,${target.id},'2026-11-24T11:30:00','2026-11-24T12:30:00','2026-11-24T12:30:00','walk-in','menunggu',1,'2026-11-24T10:30:00')`);
  await kasir(path,payload(current,target.id),409);
  assert.equal((await read()).therapist_id,therapist.id);
  sql("DELETE FROM bookings WHERE request_key='allocation-conflict'");
  current = (await kasir(path,payload(current,null))).booking;
  assert.equal(current.therapist_id,null);
  current = (await kasir(path,payload(current,therapist.id))).booking;
  const beforeLog = (await owner('state')).audit.length;
  const times = {customer_arrived_at:current.customer_arrived_at,wash_at:current.wash_at,actual_start:current.actual_start,actual_end:current.actual_end};
  await kasir(`bookings/${current.id}/times`,{original_times:times,arrival_time:'23:59',...payload(current,unqualified.id)},409);
  assert.equal((await read()).customer_arrived_at,null);
  assert.equal((await owner('state')).audit.length,beforeLog);
  sql(`INSERT INTO attendance(user_id,day,arrived,available) VALUES(${therapist.id},'2026-11-24','2026-11-24T10:30:00',1)`);
  await kasir(`bookings/${current.id}/arrive`,{time:'10:45'});
  await kasir(`bookings/${current.id}/start`,{time:'11:00'});
  current = await read();
  await kasir(path,payload(current,target.id),409);
  sql(`INSERT INTO attendance(user_id,day,arrived,available) VALUES(${target.id},'2026-11-24','2026-11-24T10:30:00',1)`);
  current = (await kasir(path,payload(current,target.id))).booking;
  assert.equal(current.therapist_id,target.id); assert.equal(current.actual_start,'2026-11-24T11:00:00');
  assert.equal(current.status,'berlangsung'); assert.equal(current.block_end,'2026-11-24T12:00:00');
  await kasir(path,payload(current,null),400);
  sql(`INSERT INTO bookings(request_key,branch_id,customer,service_id,service_name,duration,price,therapist_id,planned,block_end,room_end,kind,status,created_by,created_at)
    VALUES('allocation-busy',1,'Busy test',2,'Refleksi',60,130000,${therapist.id},'2026-11-24T15:00:00','2026-11-24T16:00:00','2026-11-24T16:00:00','walk-in','berlangsung',1,'2026-11-24T15:00:00')`);
  await kasir(path,payload(current,therapist.id),409);
  sql("DELETE FROM bookings WHERE request_key='allocation-busy'");
  await kasir(`bookings/${current.id}/finish`,{time:'12:00'});
  current = await read();
  const originalTimes={customer_arrived_at:current.customer_arrived_at,wash_at:current.wash_at,actual_start:current.actual_start,actual_end:current.actual_end};
  current = (await kasir(`bookings/${current.id}/times`,{original_times:originalTimes,wash_time:'23:59',...payload(current,therapist.id)})).booking;
  assert.equal(current.status,'selesai'); assert.equal(current.therapist_id,therapist.id);
  assert.equal(current.wash_at,'2026-11-24T23:59:00'); assert.equal(current.price,130000);
  const log=(await owner('state')).audit.find(entry=>entry.action==='Alokasi terapis reservasi diubah' && JSON.parse(entry.details).booking_id===current.id);
  assert.equal(log.user_id,cashier.id);
  const details=JSON.parse(log.details);
  assert.equal(details.sebelum.therapist_id,target.id); assert.equal(details.sesudah.therapist_id,therapist.id);
  let access=await owner('access'); const defaults=structuredClone(access.values);
  access.values.kasir.reservations=1;
  access=await owner('access',{revision:access.revision,values:access.values});
  await kasir(path,payload(current,target.id),403);
  await owner('access',{revision:access.revision,values:defaults});
  const ids=[target.id,unqualified.id,inactive.id,other.id].join(',');
  sql(`DELETE FROM bookings WHERE request_key IN ('allocation-main','allocation-other-branch');
    DELETE FROM attendance WHERE day='2026-11-24' AND user_id IN (${therapist.id},${ids});
    DELETE FROM therapist_services WHERE user_id IN (${ids}); DELETE FROM users WHERE id IN (${ids})`);
}
