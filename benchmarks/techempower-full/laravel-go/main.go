package main

import (
	"context"
	"math/rand/v2"
	"sort"
	"strconv"
	"strings"
	"sync"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/postgres"
	"go.laravel.com/routing"
	"go.laravel.com/web"
)

type Message struct {
	Message string `json:"message"`
}

type World struct {
	ID           int32 `json:"id" db:"id"`
	RandomNumber int32 `json:"randomNumber" db:"randomnumber"`
}

type Fortune struct {
	ID      int32  `db:"id"`
	Message string `db:"message"`
}

var (
	worldCacheOnce sync.Once
	worldCache     []World
	worldCacheErr  error
)

func main() {
	laravel.Run(laravel.Options{
		Routes: laravel.Routes{
			Bare: registerRoutes,
		},
		Drivers: []db.Driver{postgres.Driver},
	})
}

func registerRoutes(route *routing.Router, _ *config.Config) {
	route.Get("/json", handleJSON)
	route.Get("/plaintext", handlePlaintext)
	route.Get("/db", handleDB)
	route.Get("/queries", handleQueries)
	route.Get("/fortunes", handleFortunes)
	route.Get("/updates", handleUpdates)
	route.Get("/cached-queries", handleCachedQueries)
}

func handleJSON(*web.Request) *web.Response {
	return web.JSON(Message{Message: "Hello, World!"})
}

func handlePlaintext(*web.Request) *web.Response {
	return web.Text("Hello, World!")
}

func handleDB(r *web.Request) *web.Response {
	id := int32(rand.IntN(10000) + 1)
	world, err := db.SelectOne[World](r, "SELECT id, randomnumber FROM world WHERE id = ?", id)
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(world)
}

func handleQueries(r *web.Request) *web.Response {
	count := clampCount(r.URL.Query().Get("queries"))
	worlds := make([]World, count)
	for i := range count {
		id := int32(rand.IntN(10000) + 1)
		w, err := db.SelectOne[World](r, "SELECT id, randomnumber FROM world WHERE id = ?", id)
		if err != nil {
			return web.Fail(err)
		}
		worlds[i] = w
	}

	return web.JSON(worlds)
}

func handleFortunes(r *web.Request) *web.Response {
	fortunes, err := db.Select[Fortune](r, "SELECT id, message FROM fortune")
	if err != nil {
		return web.Fail(err)
	}

	fortunes = append(fortunes, Fortune{
		ID:      0,
		Message: "Additional fortune added at request time.",
	})
	sort.Slice(fortunes, func(i, j int) bool {
		return fortunes[i].Message < fortunes[j].Message
	})

	var b strings.Builder
	b.Grow(1024)
	b.WriteString("<!DOCTYPE html><html><head><title>Fortunes</title></head><body><table><tr><th>id</th><th>message</th></tr>")
	for _, f := range fortunes {
		b.WriteString("<tr><td>")
		b.WriteString(strconv.Itoa(int(f.ID)))
		b.WriteString("</td><td>")
		writeEscapedHTML(&b, f.Message)
		b.WriteString("</td></tr>")
	}
	b.WriteString("</table></body></html>")

	return web.HTML(b.String())
}

func handleUpdates(r *web.Request) *web.Response {
	count := clampCount(r.URL.Query().Get("queries"))
	worlds := make([]World, count)
	for i := range count {
		id := int32(rand.IntN(10000) + 1)
		w, err := db.SelectOne[World](r, "SELECT id, randomnumber FROM world WHERE id = ?", id)
		if err != nil {
			return web.Fail(err)
		}
		w.RandomNumber = int32(rand.IntN(10000) + 1)
		worlds[i] = w
	}

	sorted := make([]World, len(worlds))
	copy(sorted, worlds)
	sort.Slice(sorted, func(i, j int) bool {
		return sorted[i].ID < sorted[j].ID
	})

	err := db.Transaction(r, func(ctx context.Context) error {
		for _, w := range sorted {
			if _, err := db.Exec(ctx, "UPDATE world SET randomnumber = ? WHERE id = ?", w.RandomNumber, w.ID); err != nil {
				return err
			}
		}
		return nil
	})
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(worlds)
}

func handleCachedQueries(r *web.Request) *web.Response {
	worldCacheOnce.Do(func() {
		rows, err := db.Select[World](r, "SELECT id, randomnumber FROM world")
		if err != nil {
			worldCacheErr = err
			return
		}
		cache := make([]World, 10001)
		for _, w := range rows {
			if w.ID >= 1 && w.ID <= 10000 {
				cache[w.ID] = w
			}
		}
		worldCache = cache
	})
	if worldCacheErr != nil {
		return web.Fail(worldCacheErr)
	}

	count := clampCount(r.URL.Query().Get("count"))
	out := make([]World, count)
	for i := range count {
		out[i] = worldCache[rand.IntN(10000)+1]
	}

	return web.JSON(out)
}

func clampCount(raw string) int {
	n, err := strconv.Atoi(raw)
	if err != nil || n < 1 {
		return 1
	}
	if n > 500 {
		return 500
	}
	return n
}

func writeEscapedHTML(b *strings.Builder, s string) {
	for i := 0; i < len(s); i++ {
		switch s[i] {
		case '&':
			b.WriteString("&amp;")
		case '<':
			b.WriteString("&lt;")
		case '>':
			b.WriteString("&gt;")
		case '"':
			b.WriteString("&quot;")
		case '\'':
			b.WriteString("&#039;")
		default:
			b.WriteByte(s[i])
		}
	}
}
