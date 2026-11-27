import express from 'express';
import jwt from 'jsonwebtoken';
import fs from 'node:fs';
import crypto from 'node:crypto';
const app=express();app.use(express.json({limit:'32kb'}));
const file='/data/carritos.json';let state={};
if(fs.existsSync(file))state=JSON.parse(fs.readFileSync(file,'utf8'));
function save(next){fs.writeFileSync(file+'.tmp',JSON.stringify(next),{mode:0o600});fs.renameSync(file+'.tmp',file);state=next;}
function error(status,message){const e=new Error(message);e.status=status;throw e;}
function internal(req){const key=process.env.INTERNAL_KEY||'';const value=req.get('X-Internal-Key')||'';const a=Buffer.from(key),b=Buffer.from(value);return a.length>0&&a.length===b.length&&crypto.timingSafeEqual(a,b);}
function owner(req){const id=Number(req.params.usuario_id);if(!Number.isSafeInteger(id)||id<1)error(400,'Usuario inválido');if(internal(req))return id;let t;try{const h=req.get('Authorization')||'';if(!h.startsWith('Bearer '))throw Error();t=jwt.verify(h.slice(7),process.env.JWT_SECRET,{algorithms:['HS256']});if(!t.exp)throw Error();}catch{error(401,'Inicia sesión');}if(Number(t.sub)!==id)error(403,'Acceso denegado');return id;}
const wrap=fn=>(req,res,next)=>Promise.resolve().then(()=>fn(req,res)).catch(next);
async function get(url){let r;try{r=await fetch(url,{signal:AbortSignal.timeout(5000)});}catch{error(503,'Servicio temporalmente no disponible');}if(!r.ok)error(r.status===404?404:503,'Producto no disponible');return r.json();}
app.get('/health',(q,r)=>r.json({status:'ok'}));
app.get('/api/carrito/:usuario_id',wrap((q,r)=>{const id=owner(q);r.json({usuario_id:id,items:state[id]||[]});}));
app.post('/api/carrito/:usuario_id/agregar',wrap(async(q,r)=>{const id=owner(q);const {producto_id,cantidad}=q.body||{};if(!Number.isSafeInteger(producto_id)||producto_id<1||!Number.isSafeInteger(cantidad)||cantidad<1||cantidad>1000)error(400,'Datos inválidos');await get(`http://api-productos:8002/api/productos/${producto_id}`);const stock=await get(`http://api-inventario:8004/api/inventario/${producto_id}`);const next=structuredClone(state);const items=next[id]||[];const old=items.find(i=>i.producto_id===producto_id);if((old?.cantidad||0)+cantidad>Math.min(stock.disponibles,1000))error(409,'Inventario insuficiente');if(old)old.cantidad+=cantidad;else items.push({producto_id,cantidad});next[id]=items;save(next);r.status(201).json({usuario_id:id,items});}));
app.delete('/api/carrito/:usuario_id/producto/:producto_id',wrap((q,r)=>{const id=owner(q);const p=Number(q.params.producto_id);if(!Number.isSafeInteger(p)||p<1)error(400,'Producto inválido');const next=structuredClone(state);next[id]=(next[id]||[]).filter(x=>x.producto_id!==p);save(next);r.json({usuario_id:id,items:next[id]});}));
app.delete('/api/carrito/:usuario_id/vaciar',wrap((q,r)=>{const id=owner(q);const next=structuredClone(state);if(internal(q)&&Array.isArray(q.body?.items)){const purchased=q.body.items;next[id]=(next[id]||[]).map(i=>({...i,cantidad:i.cantidad-(purchased.find(p=>p.producto_id===i.producto_id)?.cantidad||0)})).filter(i=>i.cantidad>0); }else next[id]=[];if(internal(q)&&q.body?.pedido_id){const key=`pedido:${q.body.pedido_id}`;if(state[key])return r.json({usuario_id:id,items:state[id]||[]});next[key]=true;}save(next);r.json({usuario_id:id,items:next[id]});}));
app.use((q,r)=>r.status(404).json({error:'Ruta no encontrada'}));app.use((e,q,r,n)=>{const status=e.status||500;if(status>=500)console.error(e.message);r.status(status).json({error:status===500?'Error interno':status===400?'Datos inválidos':e.message});});
app.listen(8005,'0.0.0.0');
