package mx.tienda.pagos;
import org.springframework.boot.SpringApplication;
import org.springframework.boot.autoconfigure.SpringBootApplication;
import org.springframework.jdbc.core.JdbcTemplate;
import org.springframework.web.bind.annotation.*;
import org.springframework.http.*;
import org.springframework.web.server.ResponseStatusException;
import org.springframework.http.converter.HttpMessageNotReadableException;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.fasterxml.jackson.databind.JsonNode;
import javax.crypto.Mac;
import javax.crypto.spec.SecretKeySpec;
import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.math.BigDecimal;
import java.time.Instant;
import java.util.*;
@SpringBootApplication
public class PagosApplication {public static void main(String[] args){SpringApplication.run(PagosApplication.class,args);}}
@RestController
class PagoController {
 private final JdbcTemplate db; private final ObjectMapper mapper;
 PagoController(JdbcTemplate db,ObjectMapper mapper){this.db=db;this.mapper=mapper;}
 private ResponseStatusException err(HttpStatus s,String m){return new ResponseStatusException(s,m);}
 private boolean internal(String key){String secret=System.getenv("INTERNAL_KEY");return secret!=null&&!secret.isEmpty()&&key!=null&&MessageDigest.isEqual(secret.getBytes(StandardCharsets.UTF_8),key.getBytes(StandardCharsets.UTF_8));}
 private long user(String h){try{if(h==null||!h.startsWith("Bearer "))throw new Exception();String[] p=h.substring(7).split("\\.",-1);if(p.length!=3)throw new Exception();Base64.Decoder d=Base64.getUrlDecoder();JsonNode head=mapper.readTree(d.decode(p[0]));JsonNode body=mapper.readTree(d.decode(p[1]));Mac mac=Mac.getInstance("HmacSHA256");mac.init(new SecretKeySpec(System.getenv("JWT_SECRET").getBytes(StandardCharsets.UTF_8),"HmacSHA256"));if(!"HS256".equals(head.path("alg").asText())||!MessageDigest.isEqual(mac.doFinal((p[0]+"."+p[1]).getBytes(StandardCharsets.UTF_8)),d.decode(p[2]))||body.path("exp").asLong()<=Instant.now().getEpochSecond())throw new Exception();long id=Long.parseLong(body.path("sub").asText());if(id<1)throw new Exception();return id;}catch(Exception e){throw err(HttpStatus.UNAUTHORIZED,"Inicia sesión");}}
 @GetMapping("/health") Map<String,String> health(){db.queryForObject("SELECT 1",Integer.class);return Map.of("status","ok");}
 record Solicitud(Long pedido_id, Long usuario_id, BigDecimal monto, String metodo_pago){}
 @PostMapping("/api/pagos/procesar") ResponseEntity<Map<String,Object>> procesar(@RequestHeader(value="X-Internal-Key",required=false) String key,@RequestBody Solicitud p){
  if(!internal(key))throw err(HttpStatus.FORBIDDEN,"Acceso denegado");
  if(p.pedido_id()==null||p.pedido_id()<1||p.usuario_id()==null||p.usuario_id()<1||p.monto()==null||p.monto().signum()<=0||p.monto().scale()>2||p.monto().compareTo(new BigDecimal("999999999999.99"))>0||p.metodo_pago()==null||!Set.of("tarjeta","transferencia","rechazado").contains(p.metodo_pago()))throw err(HttpStatus.BAD_REQUEST,"Datos inválidos");
  String estado=p.metodo_pago().equals("rechazado")?"rechazado":"aprobado";
  int inserted=db.update("INSERT INTO pagos(pedido_id,usuario_id,monto,metodo_pago,estado,recibo) VALUES (?,?,?,?,?,?) ON CONFLICT(pedido_id) DO NOTHING",p.pedido_id(),p.usuario_id(),p.monto(),p.metodo_pago(),estado,"REC-"+UUID.randomUUID());
  Map<String,Object> row=find(p.pedido_id());if(((Number)row.get("usuario_id")).longValue()!=p.usuario_id()||((BigDecimal)row.get("monto")).compareTo(p.monto())!=0||!row.get("metodo_pago").equals(p.metodo_pago()))throw err(HttpStatus.CONFLICT,"Pago previo incompatible");
  return ResponseEntity.status(inserted==1?201:200).body(row);
 }
 Map<String,Object> find(long id){var rows=db.queryForList("SELECT pedido_id,usuario_id,monto,metodo_pago,estado,recibo,creado FROM pagos WHERE pedido_id=?",id);if(rows.isEmpty())throw err(HttpStatus.NOT_FOUND,"Pago no encontrado");return rows.get(0);}
 @GetMapping("/api/pagos/pedido/{id}") Map<String,Object> detalle(@PathVariable long id,@RequestHeader(value="Authorization",required=false) String h,@RequestHeader(value="X-Internal-Key",required=false) String key){boolean in=internal(key);long uid=in?0:user(h);var row=find(id);if(!in&&((Number)row.get("usuario_id")).longValue()!=uid)throw err(HttpStatus.FORBIDDEN,"Acceso denegado");return row;}
}
@RestControllerAdvice
class Errors {
 @ExceptionHandler(ResponseStatusException.class) ResponseEntity<Map<String,String>> api(ResponseStatusException e){return ResponseEntity.status(e.getStatusCode()).body(Map.of("error",Objects.toString(e.getReason(),"Solicitud inválida")));}
 @ExceptionHandler(HttpMessageNotReadableException.class) ResponseEntity<Map<String,String>> invalid(){return ResponseEntity.badRequest().body(Map.of("error","JSON inválido"));}
}
