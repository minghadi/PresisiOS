"""Owner-managed credentials, encrypted with current Windows user's DPAPI."""
import ctypes
from ctypes import wintypes
import os
import sqlite3
from flask import request, jsonify

PROVIDERS = {'firecrawl':'Firecrawl','apify':'Apify','brightdata':'Bright Data'}


def protect(value, decrypt=False):
    if os.name != 'nt':
        raise RuntimeError('Penyimpanan terenkripsi ini memerlukan Windows.')
    class Blob(ctypes.Structure):
        _fields_=[('size',wintypes.DWORD),('data',ctypes.POINTER(ctypes.c_ubyte))]
    buf=(ctypes.c_ubyte*len(value)).from_buffer_copy(value)
    source=Blob(len(value),buf);target=Blob()
    dll=ctypes.WinDLL('crypt32',use_last_error=True)
    func=dll.CryptUnprotectData if decrypt else dll.CryptProtectData
    func.argtypes=[ctypes.POINTER(Blob),ctypes.c_void_p,ctypes.c_void_p,ctypes.c_void_p,ctypes.c_void_p,wintypes.DWORD,ctypes.POINTER(Blob)]
    func.restype=wintypes.BOOL
    if not func(ctypes.byref(source),None,None,None,None,1,ctypes.byref(target)):
        raise RuntimeError('Windows tidak dapat memproses kredensial.')
    try:
        return ctypes.string_at(target.data,target.size)
    finally:
        free=ctypes.WinDLL('kernel32').LocalFree
        free.argtypes=[ctypes.c_void_p];free.restype=ctypes.c_void_p
        free(target.data)


def register_integrations(app,one,execute,roles,audit,require,stamp):
    with sqlite3.connect(app.config['DATABASE']) as con:
        con.execute('CREATE TABLE IF NOT EXISTS integration_credentials(provider TEXT PRIMARY KEY, encrypted BLOB NOT NULL, suffix TEXT NOT NULL, updated_at TEXT NOT NULL)')

    @app.get('/api/integrations')
    def integrations_list():
        roles('owner')
        items=[]
        for provider,name in PROVIDERS.items():
            row=one('SELECT suffix,updated_at FROM integration_credentials WHERE provider=?',(provider,))
            items.append(dict(provider=provider,name=name,configured=bool(row),masked=('••••••••'+row['suffix']) if row else '',updated_at=row['updated_at'] if row else None))
        return jsonify(items=items)

    @app.post('/api/integrations/<provider>')
    def integrations_save(provider):
        roles('owner')
        require(provider in PROVIDERS,'Penyedia tidak dikenal.',404)
        action=request.json.get('action','save')
        require(action in ('save','delete'),'Aksi tidak valid.')
        if action=='delete':
            execute('DELETE FROM integration_credentials WHERE provider=?',(provider,))
        else:
            key=request.json.get('key')
            require(isinstance(key,str) and 8<=len(key.strip())<=4096,'API key harus berisi 8–4096 karakter.')
            key=key.strip()
            require(not any(c.isspace() for c in key),'API key tidak boleh mengandung spasi atau baris baru.')
            try:
                encrypted=protect(key.encode('utf-8'))
            except RuntimeError:
                require(False,'Enkripsi Windows tidak tersedia. Key tidak disimpan.',503)
            execute('INSERT INTO integration_credentials(provider,encrypted,suffix,updated_at) VALUES(?,?,?,?) ON CONFLICT(provider) DO UPDATE SET encrypted=excluded.encrypted,suffix=excluded.suffix,updated_at=excluded.updated_at',
                    (provider,encrypted,key[-4:],stamp()))
        audit('Integrasi: '+action,{'provider':provider})
        return jsonify(ok=True)
