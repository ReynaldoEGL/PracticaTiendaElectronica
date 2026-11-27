package main

import (
	"crypto/subtle"
	"encoding/json"
	"errors"
	"github.com/gin-gonic/gin"
	"github.com/golang-jwt/jwt/v5"
	"log"
	"os"
	"strconv"
	"strings"
	"sync"
)

type Item struct {
	ProductoID int `json:"producto_id" binding:"required,min=1"`
	Cantidad   int `json:"cantidad" binding:"required,min=1,max=1000"`
}
type Reservation struct {
	Items  []Item `json:"items"`
	Estado string `json:"estado"`
}
type State struct {
	Stock    map[int]int         `json:"stock"`
	Reservas map[int]Reservation `json:"reservas"`
}
type ReserveRequest struct {
	PedidoID int    `json:"pedido_id" binding:"required,min=1"`
	Items    []Item `json:"items" binding:"required,min=1,max=100,dive"`
}

var mu sync.Mutex
var state = State{map[int]int{1: 20, 2: 15, 3: 30, 4: 12, 5: 10, 6: 18}, map[int]Reservation{}}

const file = "/data/inventario.json"

func save(next State) error {
	b, e := json.Marshal(next)
	if e != nil {
		return e
	}
	if e = os.WriteFile(file+".tmp", b, 0600); e != nil {
		return e
	}
	if e = os.Rename(file+".tmp", file); e != nil {
		return e
	}
	state = next
	return nil
}
func clone() State                                { b, _ := json.Marshal(state); var s State; _ = json.Unmarshal(b, &s); return s }
func fail(c *gin.Context, status int, msg string) { c.JSON(status, gin.H{"error": msg}) }
func internal(c *gin.Context) bool {
	key := os.Getenv("INTERNAL_KEY")
	return key != "" && subtle.ConstantTimeCompare([]byte(key), []byte(c.GetHeader("X-Internal-Key"))) == 1
}
func admin(c *gin.Context) bool {
	if internal(c) {
		return true
	}
	h := c.GetHeader("Authorization")
	if !strings.HasPrefix(h, "Bearer ") {
		return false
	}
	t, e := jwt.Parse(strings.TrimPrefix(h, "Bearer "), func(t *jwt.Token) (interface{}, error) { return []byte(os.Getenv("JWT_SECRET")), nil }, jwt.WithValidMethods([]string{"HS256"}), jwt.WithExpirationRequired())
	if e != nil || !t.Valid {
		return false
	}
	claims, ok := t.Claims.(jwt.MapClaims)
	return ok && claims["rol"] == "admin"
}
func main() {
	b, e := os.ReadFile(file)
	if e == nil {
		if json.Unmarshal(b, &state) != nil || state.Stock == nil || state.Reservas == nil {
			log.Fatal("Inventario inválido")
		}
	} else if errors.Is(e, os.ErrNotExist) {
		if save(state) != nil {
			log.Fatal("No se pudo guardar inventario")
		}
	} else {
		log.Fatal(e)
	}
	r := gin.Default()
	r.GET("/health", func(c *gin.Context) { c.JSON(200, gin.H{"status": "ok"}) })
	r.GET("/api/inventario/:producto_id", func(c *gin.Context) {
		id, e := strconv.Atoi(c.Param("producto_id"))
		if e != nil || id < 1 {
			fail(c, 400, "Producto inválido")
			return
		}
		mu.Lock()
		defer mu.Unlock()
		c.JSON(200, gin.H{"producto_id": id, "disponibles": state.Stock[id]})
	})
	r.POST("/api/inventario/reabastecer", func(c *gin.Context) {
		if !admin(c) {
			fail(c, 403, "Acceso denegado")
			return
		}
		var v Item
		if c.ShouldBindJSON(&v) != nil {
			fail(c, 400, "Datos inválidos")
			return
		}
		mu.Lock()
		defer mu.Unlock()
		s := clone()
		if s.Stock[v.ProductoID] > 1000000-v.Cantidad {
			fail(c, 400, "Límite de inventario")
			return
		}
		s.Stock[v.ProductoID] += v.Cantidad
		if save(s) != nil {
			fail(c, 500, "No se pudo guardar")
			return
		}
		c.JSON(200, gin.H{"producto_id": v.ProductoID, "disponibles": s.Stock[v.ProductoID]})
	})
	r.POST("/api/inventario/reservar", func(c *gin.Context) {
		if !internal(c) {
			fail(c, 403, "Acceso denegado")
			return
		}
		var v ReserveRequest
		if c.ShouldBindJSON(&v) != nil {
			fail(c, 400, "Datos inválidos")
			return
		}
		mu.Lock()
		defer mu.Unlock()
		if old, ok := state.Reservas[v.PedidoID]; ok {
			a, _ := json.Marshal(old.Items)
			b, _ := json.Marshal(v.Items)
			if string(a) != string(b) {
				fail(c, 409, "Reserva incompatible")
				return
			}
			c.JSON(200, old)
			return
		}
		s := clone()
		for _, i := range v.Items {
			if s.Stock[i.ProductoID] < i.Cantidad {
				fail(c, 409, "Inventario insuficiente")
				return
			}
			s.Stock[i.ProductoID] -= i.Cantidad
		}
		res := Reservation{v.Items, "reservada"}
		s.Reservas[v.PedidoID] = res
		if save(s) != nil {
			fail(c, 500, "No se pudo guardar")
			return
		}
		c.JSON(201, res)
	})
	for _, action := range []string{"confirmar", "liberar"} {
		a := action
		r.POST("/api/inventario/"+a, func(c *gin.Context) {
			if !internal(c) {
				fail(c, 403, "Acceso denegado")
				return
			}
			var v struct {
				PedidoID int `json:"pedido_id" binding:"required,min=1"`
			}
			if c.ShouldBindJSON(&v) != nil {
				fail(c, 400, "Pedido inválido")
				return
			}
			mu.Lock()
			defer mu.Unlock()
			res, ok := state.Reservas[v.PedidoID]
			if !ok {
				fail(c, 404, "Reserva no encontrada")
				return
			}
			target := "confirmada"
			if a == "liberar" {
				target = "liberada"
			}
			if res.Estado == target {
				c.JSON(200, res)
				return
			}
			if res.Estado != "reservada" {
				fail(c, 409, "Reserva no modificable")
				return
			}
			s := clone()
			if target == "liberada" {
				for _, i := range res.Items {
					s.Stock[i.ProductoID] += i.Cantidad
				}
			}
			res.Estado = target
			s.Reservas[v.PedidoID] = res
			if save(s) != nil {
				fail(c, 500, "No se pudo guardar")
				return
			}
			c.JSON(200, res)
		})
	}
	r.NoRoute(func(c *gin.Context) { fail(c, 404, "Ruta no encontrada") })
	if err := r.Run(":8004"); err != nil {
		log.Fatal(err)
	}
}
