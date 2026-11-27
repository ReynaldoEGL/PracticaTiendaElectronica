import { Component, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { HttpClient, HttpHeaders, provideHttpClient } from '@angular/common/http';
import { bootstrapApplication } from '@angular/platform-browser';
import { firstValueFrom } from 'rxjs';
interface Product { id:number; nombre:string; descripcion:string; precio:number; categoria:string; imagen_url:string; promedio?:number; }
interface User {id:number; nombre:string; correo:string; rol:string;}
interface Item {producto_id:number; cantidad:number; nombre?:string; precio?:number;}
interface Order {id:number; items:Item[]; estado:string; total:number; costo_envio:number; guia:string|null; creado:string; metodo_pago:string;}
interface Review {usuario_id:number; calificacion:number; comentario:string;}
interface Payment {estado:string; recibo:string; monto:number; metodo_pago:string;}
interface Quote {costo_envio:number; dias_estimados:number;}
type View='catalogo'|'detalle'|'carrito'|'pedidos'|'login'|'perfil';
@Component({selector:'app-root',standalone:true,imports:[CommonModule,FormsModule],templateUrl:'./app.html'})
class AppComponent {
 private http=inject(HttpClient);
 user:User|null=null;token='';view:View='catalogo';products:Product[]=[];cart:Item[]=[];orders:Order[]=[];selected:Product|null=null;reviews:Review[]=[];stock=0;qty=1;search='';category='';message='';isError=false;busy=false;register=false;nombre='';correo='';contrasena='';direccion='';cp='';metodo='tarjeta';quote:Quote|null=null;reviewText='';rating=5;tracking:Record<number,string>={};payments:Record<number,Payment>={};
 constructor(){try{this.token=sessionStorage.getItem('token')||'';this.user=JSON.parse(sessionStorage.getItem('usuario')||'null');if(!this.token)this.user=null;}catch{this.user=null;this.token='';}void this.task(async()=>{await this.loadProducts();if(this.user)await this.loadCart();});}
 private headers(){return this.token?new HttpHeaders({Authorization:`Bearer ${this.token}`}):new HttpHeaders();}
 private get<T>(path:string){return firstValueFrom(this.http.get<T>('/api/'+path,{headers:this.headers()}));}
 private post<T>(path:string,data:unknown){return firstValueFrom(this.http.post<T>('/api/'+path,data,{headers:this.headers()}));}
 private del<T>(path:string){return firstValueFrom(this.http.delete<T>('/api/'+path,{headers:this.headers()}));}
 async task(fn:()=>Promise<void>){if(this.busy)return;this.busy=true;this.message='';this.isError=false;try{await fn();}catch(e:any){if(e.status===401&&this.user){this.logout();}this.message=e?.error?.error||e?.error?.detail||'No fue posible completar la operación. Intenta nuevamente.';this.isError=true;}finally{this.busy=false;}}
 get categories(){return [...new Set(this.products.map(p=>p.categoria))];}
 get filtered(){const q=this.search.trim().toLowerCase();return this.products.filter(p=>(!this.category||p.categoria===this.category)&&(!q||(p.nombre+' '+p.descripcion).toLowerCase().includes(q)));}
 get cartCount(){return this.cart.reduce((s,i)=>s+i.cantidad,0);}
 get subtotal(){return this.cart.reduce((s,i)=>s+(i.precio||0)*i.cantidad,0);}
 icon(p:Product){return ['🎧','⌨️','🖱️','🔊','🎒','💻'][p.id-1]||'📦';}
 async loadProducts(){this.products=await this.get<Product[]>('productos');await Promise.all(this.products.map(async p=>{const r=await this.get<{promedio:number}>('resenas/producto/'+p.id);p.promedio=r.promedio;}));}
 async loadCart(){if(!this.user)return;const result=await this.get<{items:Item[]}>('carrito/'+this.user.id);this.cart=await Promise.all(result.items.map(async i=>{const p=await this.get<Product>('productos/'+i.producto_id);return {...i,nombre:p.nombre,precio:p.precio};}));this.quote=null;}
 async loadOrders(){if(this.user)this.orders=await this.get<Order[]>('pedidos/usuario/'+this.user.id);}
 navigate(v:View){void this.task(async()=>{if(['carrito','pedidos','perfil'].includes(v)&&!this.user){this.view='login';return;}this.view=v;if(v==='catalogo')await this.loadProducts();if(v==='carrito')await this.loadCart();if(v==='pedidos')await this.loadOrders();if(v==='perfil'&&this.user)this.user=await this.get<User>('usuarios/'+this.user.id);});}
 open(p:Product){void this.task(async()=>{this.selected=await this.get<Product>('productos/'+p.id);this.view='detalle';this.qty=1;await this.refreshDetail();});}
 refresh(){void this.task(async()=>{await this.refreshDetail();});}
 async refreshDetail(){if(!this.selected)return;const [s,r]=await Promise.all([this.get<{disponibles:number}>('inventario/'+this.selected.id),this.get<{resenas:Review[],promedio:number}>('resenas/producto/'+this.selected.id)]);this.stock=s.disponibles;this.reviews=r.resenas;this.selected.promedio=r.promedio;}
 login(){void this.task(async()=>{if(this.register){await this.post('usuarios/registro',{nombre:this.nombre,correo:this.correo,contrasena:this.contrasena});this.register=false;}const r=await this.post<{token:string,usuario:User}>('usuarios/login',{correo:this.correo,contrasena:this.contrasena});this.token=r.token;this.user=r.usuario;sessionStorage.setItem('token',r.token);sessionStorage.setItem('usuario',JSON.stringify(r.usuario));this.contrasena='';this.view='catalogo';await this.loadCart();await this.loadProducts();this.message='Sesión iniciada';});}
 logout(){this.token='';this.user=null;this.cart=[];this.orders=[];this.payments={};this.tracking={};this.quote=null;this.view='catalogo';sessionStorage.removeItem('token');sessionStorage.removeItem('usuario');}
 add(p:Product,cantidad=1){if(!this.user){this.navigate('login');return;}void this.task(async()=>{await this.post('carrito/'+this.user!.id+'/agregar',{producto_id:p.id,cantidad});await this.loadCart();this.message='Producto agregado al carrito';});}
 remove(i:Item){void this.task(async()=>{await this.del('carrito/'+this.user!.id+'/producto/'+i.producto_id);await this.loadCart();});}
 empty(){void this.task(async()=>{await this.del('carrito/'+this.user!.id+'/vaciar');await this.loadCart();});}
 quoteShipping(){void this.task(async()=>{this.quote=await this.post<Quote>('envios/cotizar',{codigo_postal:this.cp,cantidad:this.cartCount});});}
 checkout(){void this.task(async()=>{if(!this.user||!this.cart.length||!this.quote)return;const order=await this.post<Order>('pedidos',{usuario_id:this.user.id,direccion:this.direccion,codigo_postal:this.cp,metodo_pago:this.metodo,idempotency_key:crypto.randomUUID()});this.view='pedidos';await this.loadOrders();await this.finish(order.id);});}
 retry(id:number){void this.task(async()=>{await this.finish(id);});}
 async finish(id:number){const o=await this.post<Order>('pedidos/'+id+'/checkout',{});await this.loadOrders();await this.loadCart();this.message=o.estado==='pagado'?'Compra confirmada. Tu guía ya está disponible.':o.estado==='cancelado'?'Pedido cancelado. No se realizó ningún cobro.':'Pedido '+o.estado;this.isError=o.estado==='cancelado';}
 track(o:Order){void this.task(async()=>{if(o.guia){const r=await this.get<{estado:string}>('envios/rastreo/'+o.guia);this.tracking[o.id]=r.estado;}});}
 receipt(o:Order){void this.task(async()=>{this.payments[o.id]=await this.get<Payment>('pagos/pedido/'+o.id);});}
 review(){if(!this.user){this.navigate('login');return;}void this.task(async()=>{if(!this.selected)return;await this.post('resenas',{producto_id:this.selected.id,usuario_id:this.user!.id,calificacion:Number(this.rating),comentario:this.reviewText});this.reviewText='';await this.refreshDetail();this.message='Reseña publicada';});}
}
bootstrapApplication(AppComponent,{providers:[provideHttpClient()]}).catch(console.error);
