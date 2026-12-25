import assert from 'node:assert/strict';

export async function verifyGoogleContacts({owner,kasir,manager}) {
  await owner('customers',{branch_id:1,name:'CSV Existing',phone:'083999989001'});
  const csv = '\uFEFFFirst Name,Last Name,Phone 1 - Value,Phone 2 - Value,Notes\r\n'
    + 'CSV,Existing,+6283999989001,,Keep original\r\n'
    + 'CSV Budi,Import,+6282199989001,,"Imported note, with comma\nsecond line"\r\n'
    + 'csv budi,import,082199989001,,Duplicate\r\n'
    + 'CSV Mei,Lin,+65 8123 4099,,International\r\n'
    + 'CSV Bad,,invalid,,Bad number\r\n'
    + 'CSV Rina,,082199989002,+44 7700 900123,Extra number\r\n';
  const payload={action:'preview',branch_id:1,filename:'google-contacts.csv',content:Buffer.from(csv).toString('base64')};
  const preview=await kasir('customers/import',payload);
  assert.deepEqual(preview.summary,{total:6,ready:3,imported:0,duplicates:2,invalid:1});
  assert.equal((await owner('customers?branch=1&q=CSV%20Budi')).items.length,0);
  await kasir('customers/import',{...payload,branch_id:2},403);
  await manager('customers/import',{...payload,branch_id:2},403);
  await kasir('customers/import',{...payload,action:'import'},409);
  await kasir('customers/import',{...payload,action:'import',confirmed:true,preview_hash:'wrong'},409);
  const result=await kasir('customers/import',{...payload,action:'import',confirmed:true,preview_hash:preview.preview_hash});
  assert.deepEqual(result.summary,{total:6,ready:0,imported:3,duplicates:2,invalid:1});
  const customer=(await owner('customers?branch=1&q=082199989001')).items[0];
  assert.equal(customer.name,'CSV Budi Import');
  const profile=await owner(`customers/${customer.id}`);
  assert.equal(profile.note.body,'Imported note, with comma\nsecond line');assert.equal(profile.note.revision,1);
  const logs=await owner(`customers/${customer.id}/notes`);assert.equal(logs.items.length,1);assert.equal(logs.items[0].actor_name,'Kasir');
  const extra=result.items.find(item=>item.name==='CSV Rina');
  assert.ok((await owner(`customers/${extra.customer_id}`)).note.body.includes('+447700900123'));
  await kasir(`customers/${customer.id}/notes`,{booking_id:null,body:'Edited after import',revision:1});
  const retry=await kasir('customers/import',{...payload,action:'import',confirmed:true,preview_hash:preview.preview_hash});
  assert.equal(retry.summary.imported,0);assert.equal(retry.summary.duplicates,5);
  assert.equal((await owner(`customers/${customer.id}`)).note.body,'Edited after import');
  assert.equal((await owner('customers?branch=2&q=CSV')).items.length,0);
  const large=Buffer.from('Name,Phone 1 - Value,Unused field\nCSV Large,082199989003,'+'a'.repeat(80000));
  assert.equal((await owner('customers/import',{...payload,content:large.toString('base64')})).summary.ready,1);
  await owner('customers',{branch_id:1,name:'Too large',phone:'082199989004',extra:'a'.repeat(70000)},413);
  await owner('customers/import',{...payload,filename:'wrong.txt'},400);
  await owner('customers/import',{...payload,content:Buffer.from('wrong,format\n1,2').toString('base64')},400);
  await owner('customers/import',undefined,405);
  const legacy=Buffer.from('Name,Given Name,Family Name,Phone 1 - Type,Phone 1 - Value,Notes\nCSV Legacy,,,Mobile,+6282199989005,Legacy note');
  const legacyPreview=await manager('customers/import',{...payload,content:legacy.toString('base64')});
  assert.equal(legacyPreview.items[0].phone,'082199989005');
  const audit=(await owner('state')).audit.find(item=>item.action==='Customer diimpor dari Google CSV');
  assert.ok(audit);assert.ok(!audit.details.includes('082199989001'));assert.ok(!audit.details.includes('Imported note'));
}
