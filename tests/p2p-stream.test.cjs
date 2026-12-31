const {test}=require('node:test');
const assert=require('node:assert/strict');
const vm=require('node:vm');
const fs=require('node:fs');

// Exercise the browser receiver without a live session, network or filesystem.
async function receiver(canStream) {
    const elements={};
    const messages=[];
    const channel={readyState:'open',send:value=>messages.push(value)};
    const file={bytes:0,async write(block){this.bytes+=block.byteLength;},
        async close(){this.closed=true;},async abort(){this.aborted=true;}};
    class Peer {
        createDataChannel(){return channel;}
        close(){}
        async setLocalDescription(){this.iceGatheringState='complete';this.localDescription={sdp:'offer'};}
        async setRemoteDescription(){}
    }
    const context={
        location:{hash:'#'+'a'.repeat(64)},isSecureContext:true,RTCPeerConnection:Peer,
        showSaveFilePicker:canStream ? async()=>({createWritable:async()=>file}):undefined,
        document:{getElementById:id=>elements[id]??={dataset:{},replaceChildren(){}}},
        addEventListener(){},setTimeout(fn,delay){if(delay===1500)fn();},clearTimeout(){},clearInterval(){},
        AbortSignal,ArrayBuffer,fetch:async()=>({ok:true,json:async()=>({ticket:'test',answer:'answer'})})
    };
    context.window=context;
    vm.runInNewContext(fs.readFileSync('js/p2p.js','utf8'),context);
    await elements.join.onclick();
    await channel.onmessage({data:JSON.stringify({name:'large.bin',size:256*1024*1024+7})});
    return {elements,messages,channel,file};
}

test('direct disk reception above the in-memory limit',async()=>{
    const {elements,messages,channel,file}=await receiver(true);
    await elements.accept.onclick();
    const data=new ArrayBuffer(16384);
    for(let i=0;i<16384;i++){
        await channel.onmessage({data});
        if(i%128===0)await new Promise(resolve=>setImmediate(resolve));
    }
    await channel.onmessage({data:new ArrayBuffer(7)});
    await channel.onmessage({data:'end'});
    assert.equal(file.bytes,256*1024*1024+7);
    assert.ok(file.closed);
    assert.deepEqual(messages,['accept','ok']);
    assert.ok(elements.save.hidden);
});

test('unsupported browsers reject large files before accepting',async()=>{
    const {elements,messages}=await receiver(false);
    assert.match(elements.status.textContent,/Windows/);
    assert.deepEqual(messages,[]);
});

test('partial reception cancels disk writes',async()=>{
    const {elements,channel,file,messages}=await receiver(true);
    await elements.accept.onclick();
    await channel.onmessage({data:'end'});
    assert.ok(file.aborted);
    assert.deepEqual(messages,['accept']);
});
