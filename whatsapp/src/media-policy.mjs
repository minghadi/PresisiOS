const visualTypes=new Set(['imageMessage','videoMessage','ptvMessage','stickerMessage']);
const visualExtension=/\.(?:jpe?g|png|gif|webp|bmp|tiff?|avif|heic|heif|svg|ico|mp4|m4v|mov|avi|mkv|webm|3gp|mpeg|mpg|mts|m2ts|ogv)$/i;

export function isVisualAttachment(type,mime='',name=''){
 return visualTypes.has(type) || /^(?:image|video)\//i.test(String(mime||'').trim()) || (type==='documentMessage' && visualExtension.test(String(name||'').trim()));
}
