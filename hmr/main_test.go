package main

import (
	"bufio"
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func write(t *testing.T, path, body string, age time.Duration) {
	t.Helper()
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, []byte(body), 0o644); err != nil {
		t.Fatal(err)
	}
	when := time.Now().Add(age)
	if err := os.Chtimes(path, when, when); err != nil {
		t.Fatal(err)
	}
}

func TestScan(t *testing.T) {
	dir := t.TempDir()
	write(t, filepath.Join(dir, "ui", "Index.lyn"), "<p>one</p>", 0)
	write(t, filepath.Join(dir, "ui", "notes.txt"), "ignored", 0)
	write(t, filepath.Join(dir, "ui", "node_modules", "x.lyn"), "ignored", 0)
	write(t, filepath.Join(dir, "views", "home.blade.php"), "<p>view</p>", 0)
	write(t, filepath.Join(dir, "public", "site.css"), "body{}", 0)
	write(t, filepath.Join(dir, "runtime.js"), "js", 0)
	w := Watch{
		Code:  []string{filepath.Join(dir, "ui"), filepath.Join(dir, "runtime.js")},
		Views: []string{filepath.Join(dir, "views")},
		CSS:   []string{filepath.Join(dir, "public")},
	}

	a := w.Scan()
	if b := w.Scan(); a.Code != b.Code || a.CSS != b.CSS {
		t.Fatal("the fingerprint is stable while nothing changes")
	}
	if len(a.files) != 4 {
		t.Fatalf("watched %d files, want 4: %v", len(a.files), a.files)
	}

	write(t, filepath.Join(dir, "ui", "notes.txt"), "still ignored", time.Second)
	write(t, filepath.Join(dir, "ui", "node_modules", "x.lyn"), "still ignored", time.Second)
	if b := w.Scan(); b.Code != a.Code {
		t.Fatal("other files and skipped directories don't count")
	}

	write(t, filepath.Join(dir, "ui", "Index.lyn"), "<p>two</p>", 2*time.Second)
	b := w.Scan()
	if b.Code == a.Code || b.CSS != a.CSS {
		t.Fatal("a .lyn edit changes the code fingerprint only")
	}
	if got := Changed(a, b, dir); strings.Join(got, ",") != "ui/Index.lyn" {
		t.Fatalf("changed = %v", got)
	}

	write(t, filepath.Join(dir, "public", "site.css"), "body{color:red}", 3*time.Second)
	c := w.Scan()
	if c.Code != b.Code || c.CSS == b.CSS {
		t.Fatal("a stylesheet edit changes the css fingerprint only")
	}

	write(t, filepath.Join(dir, "views", "home.blade.php"), "<p>edited</p>", 4*time.Second)
	if d := w.Scan(); d.Code == c.Code {
		t.Fatal("a view edit changes the code fingerprint")
	}

	// Same size, same time (a coarse-clock drive, or two saves within its tick): the content still counts
	index := filepath.Join(dir, "ui", "Index.lyn")
	stamp := time.Now().Truncate(time.Second)
	write(t, index, "<p>AAA</p>", 0)
	os.Chtimes(index, stamp, stamp)
	before := w.Scan()
	write(t, index, "<p>BBB</p>", 0)
	os.Chtimes(index, stamp, stamp)
	if after := w.Scan(); after.Code == before.Code {
		t.Fatal("an edit that keeps the size and the time is still seen")
	}
	if again := w.Scan(); again.Code != w.Scan().Code {
		t.Fatal("and the fingerprint is stable afterwards")
	}

	os.Remove(filepath.Join(dir, "runtime.js"))
	e := w.Scan()
	if got := Changed(c, e, dir); !contains(got, "runtime.js") {
		t.Fatalf("a removed file is reported: %v", got)
	}
}

func contains(list []string, s string) bool {
	for _, v := range list {
		if v == s {
			return true
		}
	}
	return false
}

func TestStreamAndProxy(t *testing.T) {
	php := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("X-Seen-Host", r.Host)
		io.WriteString(w, "page "+r.URL.RequestURI())
	}))
	defer php.Close()
	target, _ := url.Parse(php.URL)

	hub := NewHub(Fingerprint{Code: "c1", CSS: "s1"}, false, NewAccess("127.0.0.1:0", nil))
	mux := http.NewServeMux()
	mux.Handle("/_lyn/hmr", hub)
	mux.Handle("/", proxy(target))
	front := httptest.NewServer(mux)
	defer front.Close()

	// Other requests go through to PHP, with the browser's Host
	res, err := http.Get(front.URL + "/products?q=a")
	if err != nil {
		t.Fatal(err)
	}
	body, _ := io.ReadAll(res.Body)
	res.Body.Close()
	if string(body) != "page /products?q=a" || res.Header.Get("X-Seen-Host") != strings.TrimPrefix(front.URL, "http://") {
		t.Fatalf("proxied: %q host %q", body, res.Header.Get("X-Seen-Host"))
	}

	// A plain GET gets the fingerprint, as from the PHP endpoint
	res, _ = http.Get(front.URL + "/_lyn/hmr")
	var fp Fingerprint
	json.NewDecoder(res.Body).Decode(&fp)
	res.Body.Close()
	if fp.Code != "c1" || fp.CSS != "s1" || !strings.HasPrefix(res.Header.Get("Content-Type"), "application/json") {
		t.Fatalf("json: %+v %s", fp, res.Header.Get("Content-Type"))
	}

	// EventSource gets the current fingerprint at once, then each change
	req, _ := http.NewRequest("GET", front.URL+"/_lyn/hmr", nil)
	req.Header.Set("Accept", "text/event-stream")
	res, err = http.DefaultClient.Do(req)
	if err != nil {
		t.Fatal(err)
	}
	defer res.Body.Close()
	if ct := res.Header.Get("Content-Type"); !strings.HasPrefix(ct, "text/event-stream") {
		t.Fatalf("content type %s", ct)
	}
	events := make(chan string, 4)
	go func() {
		sc := bufio.NewScanner(res.Body)
		for sc.Scan() {
			if line := sc.Text(); strings.HasPrefix(line, "data: ") {
				events <- strings.TrimPrefix(line, "data: ")
			}
		}
	}()
	next := func() string {
		select {
		case e := <-events:
			return e
		case <-time.After(3 * time.Second):
			t.Fatal("no event")
			return ""
		}
	}
	if e := next(); e != `{"code":"c1","css":"s1"}` {
		t.Fatalf("first event %s", e)
	}
	for i := 0; i < 50 && hubClients(hub) == 0; i++ {
		time.Sleep(10 * time.Millisecond)
	}
	if n := hub.Publish(Fingerprint{Code: "c2", CSS: "s1", Changed: []string{"ui/Index.lyn"}}); n != 1 {
		t.Fatalf("published to %d", n)
	}
	if e := next(); e != `{"code":"c2","css":"s1","changed":["ui/Index.lyn"]}` {
		t.Fatalf("pushed event %s", e)
	}
}

// PHP trusts X-Forwarded-For from the binary as the client's address (Lyn Studio is localhost-only), so a
// client must not be able to set it: what PHP gets is only the address the connection came from.
func TestProxyDropsUnderscoreForwardingHeaders(t *testing.T) {
	seen := make(chan http.Header, 1)
	php := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { seen <- r.Header }))
	defer php.Close()
	target, _ := url.Parse(php.URL)
	front := httptest.NewServer(proxy(target))
	defer front.Close()
	req, _ := http.NewRequest("GET", front.URL, nil)
	req.Header["X_Forwarded_For"] = []string{"10.9.9.9"}
	req.Header["X-Forwarded_Proto"] = []string{"https"}
	req.Header["Api_key"] = []string{"k"}
	res, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatal(err)
	}
	res.Body.Close()
	got := <-seen
	for name := range got {
		if strings.Contains(name, "_") && name != "Api_key" {
			t.Fatalf("%s reached PHP, which reads it as the proxy's own header", name)
		}
	}
	if got["Api_key"] == nil || got.Get("X-Forwarded-For") != "127.0.0.1" {
		t.Fatalf("headers: %v", got)
	}
}

func TestProxyForwardsOnlyTheClientAddress(t *testing.T) {
	php := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		io.WriteString(w, strings.Join(r.Header.Values("X-Forwarded-For"), "|"))
	}))
	defer php.Close()
	target, _ := url.Parse(php.URL)
	front := httptest.NewServer(proxy(target))
	defer front.Close()

	for _, spoofed := range []string{"", "127.0.0.1", "203.0.113.7, 127.0.0.1"} {
		req, _ := http.NewRequest("GET", front.URL+"/_lyn/studio", nil)
		if spoofed != "" {
			req.Header.Set("X-Forwarded-For", spoofed)
			req.Header.Add("X-Forwarded-For", "::1")
		}
		res, err := http.DefaultClient.Do(req)
		if err != nil {
			t.Fatal(err)
		}
		body, _ := io.ReadAll(res.Body)
		res.Body.Close()
		// The test's client connects from 127.0.0.1: that, alone, is what PHP must see
		if string(body) != "127.0.0.1" {
			t.Fatalf("sent X-Forwarded-For %q, PHP got %q", spoofed, body)
		}
	}
}

// A tunnel on the developer's machine connects from 127.0.0.1 for visitors from anywhere, and the binary replaces
// the headers that tell: X-Lyn-Forwarded says so instead, and the client can't choose it.
func TestProxySaysWhetherARequestWasPassedOn(t *testing.T) {
	php := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		seen := []string{}
		for name, values := range r.Header {
			if strings.EqualFold(strings.ReplaceAll(name, "_", "-"), "X-Lyn-Forwarded") {
				seen = append(seen, values...)
			}
		}
		io.WriteString(w, strings.Join(seen, "|"))
	}))
	defer php.Close()
	target, _ := url.Parse(php.URL)
	front := httptest.NewServer(proxy(target))
	defer front.Close()

	for header, want := range map[string]string{
		"": "0", "Accept-Language": "0", "Origin": "0", "X-Lyn-Admin": "0",
		"X-Forwarded-For": "1", "X-Forwarded-Proto": "1", "X_Forwarded_Host": "1", "Forwarded": "1", "Via": "1",
		"X-Real-IP": "1", "CF-Connecting-IP": "1", "Cf-Ray": "1", "True-Client-IP": "1", "X-Original-Host": "1",
		"Fly-Client-IP": "1",
	} {
		req, _ := http.NewRequest("GET", front.URL, nil)
		if header != "" {
			req.Header[header] = []string{"203.0.113.7"}
		}
		req.Header["X-Lyn-Forwarded"] = []string{"0"} // the visitor's own words don't count
		req.Header["X_Lyn_Forwarded"] = []string{"0"}
		res, err := http.DefaultClient.Do(req)
		if err != nil {
			t.Fatal(err)
		}
		body, _ := io.ReadAll(res.Body)
		res.Body.Close()
		if string(body) != want {
			t.Fatalf("sent %q: PHP got X-Lyn-Forwarded %q, want %q", header, body, want)
		}
	}
}

func hubClients(h *Hub) int {
	h.mu.Lock()
	defer h.mu.Unlock()
	return len(h.clients)
}

func ask(hub *Hub, host string, headers ...string) *httptest.ResponseRecorder {
	r := httptest.NewRequest("GET", "/_lyn/hmr", nil)
	r.Host = host
	for i := 0; i < len(headers); i += 2 {
		r.Header.Set(headers[i], headers[i+1])
	}
	rec := httptest.NewRecorder()
	hub.ServeHTTP(rec, r)
	return rec
}

func TestSidecarAllowsLocalOrigins(t *testing.T) {
	hub := NewHub(Fingerprint{Code: "c", CSS: "s"}, true, NewAccess("127.0.0.1:8080", []string{"https://dev.example.com/"}))
	for _, origin := range []string{"http://localhost:8000", "http://127.0.0.1:3000", "http://[::1]:3000", "http://shop.test", "https://dev.example.com"} {
		rec := ask(hub, "127.0.0.1:8080", "Origin", origin)
		if rec.Code != 200 || rec.Header().Get("Access-Control-Allow-Origin") != origin || rec.Header().Get("Vary") != "Origin" {
			t.Fatalf("%s: %d %v", origin, rec.Code, rec.Header())
		}
	}
	for _, origin := range []string{"https://evil.example", "null", "http://localhost.evil.example", "http://192.168.1.5"} {
		rec := ask(hub, "127.0.0.1:8080", "Origin", origin)
		if rec.Code != http.StatusForbidden || rec.Header().Get("Access-Control-Allow-Origin") != "" {
			t.Fatalf("%s may read the stream: %d %v", origin, rec.Code, rec.Header())
		}
	}
	rec := httptest.NewRecorder()
	r := httptest.NewRequest("POST", "/_lyn/hmr", nil)
	r.Host = "localhost"
	hub.ServeHTTP(rec, r)
	if rec.Code != http.StatusMethodNotAllowed {
		t.Fatalf("POST answered %d", rec.Code)
	}
}

func TestStreamRefusesOtherSites(t *testing.T) {
	t.Setenv("LYN_STUDIO_HOSTS", "dev.example.com, other.example")
	hub := NewHub(Fingerprint{Code: "c", CSS: "s"}, false, NewAccess("my-mac.local:8080", nil))
	for _, host := range []string{"localhost:8080", "127.0.0.1:8080", "[::1]:8080", "192.168.1.5:8080", "app.localhost", "my-mac.local:8080", "dev.example.com"} {
		if rec := ask(hub, host, "Origin", "http://"+host, "Sec-Fetch-Site", "same-origin"); rec.Code != 200 {
			t.Fatalf("%s: %d %s", host, rec.Code, rec.Body)
		}
	}
	if rec := ask(hub, "rebind.evil.example:8080"); rec.Code != http.StatusForbidden {
		t.Fatalf("a rebinding host got %d", rec.Code)
	}
	if rec := ask(hub, "localhost:8080", "Sec-Fetch-Site", "cross-site"); rec.Code != http.StatusForbidden {
		t.Fatalf("another site got %d", rec.Code)
	}
}

func TestStreamsAreLimited(t *testing.T) {
	old := MaxClients
	MaxClients = 1
	defer func() { MaxClients = old }()
	hub := NewHub(Fingerprint{Code: "c", CSS: "s"}, false, NewAccess("127.0.0.1:8080", nil))
	ch, _ := hub.subscribe()
	if rec := ask(hub, "localhost:8080", "Accept", "text/event-stream"); rec.Code != http.StatusServiceUnavailable {
		t.Fatalf("one stream too many got %d", rec.Code)
	}
	hub.unsubscribe(ch)
}

func TestWatchLoopPublishesOnce(t *testing.T) {
	dir := t.TempDir()
	file := filepath.Join(dir, "A.lyn")
	write(t, file, "a", 0)
	w := Watch{Code: []string{dir}}
	got := make(chan []string, 4)
	ctx, cancel := contextWithCancel()
	defer cancel()
	go watchLoop(ctx, &w, w.Scan(), 20*time.Millisecond, func(_ Snapshot, changed []string, timing *Timing) {
		if timing == nil || timing.Settle < 30 {
			t.Errorf("timing %+v", timing)
		}
		got <- changed
	}, dir)
	write(t, file, "b", time.Second)
	select {
	case c := <-got:
		if strings.Join(c, ",") != "A.lyn" {
			t.Fatalf("changed %v", c)
		}
	case <-time.After(3 * time.Second):
		t.Fatal("no update")
	}
	select {
	case c := <-got:
		t.Fatalf("a second update for one save: %v", c)
	case <-time.After(200 * time.Millisecond):
	}
}

func TestFlags(t *testing.T) {
	if code := run([]string{"-version"}); code != 0 {
		t.Fatal("-version")
	}
	if code := run([]string{"-listen", "127.0.0.1:0"}); code != 1 {
		t.Fatal("nothing to watch is an error")
	}
	if code := run([]string{"-code", ".", "--", "php"}); code != 1 {
		t.Fatal("a command without -upstream is an error")
	}
}

func contextWithCancel() (context.Context, context.CancelFunc) {
	return context.WithCancel(context.Background())
}
