import asyncio, sys, os
LISTEN=33908; TARGET=('127.0.0.1',33907)
MODE_FILE=os.path.join(os.path.dirname(__file__),'proxy.mode')
def mode():
    try: return open(MODE_FILE).read().strip()
    except Exception: return 'pass'
async def pipe_up(r,w,cr,cw):
    # client -> server; detect COMMIT query (COM_QUERY = 0x03)
    while True:
        d=await r.read(65536)
        if not d: break
        m=mode()
        if b'COMMIT' in d and d[4:5]==b'\x03' and m!='pass':
            if m=='drop_before':
                cw.close(); w.close(); return
            if m=='delay':
                await asyncio.sleep(3)
            w.write(d); await w.drain()
            if m=='drop_after':
                cw.close()                 # client never sees the response
                await asyncio.sleep(1.0)   # keep server side open so COMMIT completes
                w.close(); return
            continue
        w.write(d); await w.drain()
    w.close()
async def pipe_down(r,w):
    while True:
        d=await r.read(65536)
        if not d: break
        w.write(d); await w.drain()
    w.close()
async def handle(cr,cw):
    sr,sw=await asyncio.open_connection(*TARGET)
    await asyncio.gather(pipe_up(cr,sw,cr,cw),pipe_down(sr,cw),return_exceptions=True)
async def main():
    srv=await asyncio.start_server(handle,'127.0.0.1',LISTEN)
    async with srv: await srv.serve_forever()
asyncio.run(main())
