// lyn-hmr pushes hot reloads to the browser for Lyn's dev servers.
//
// It sits in front of the PHP server on the port the browser uses: GET /_lyn/hmr becomes an event stream
// (Server-Sent Events) that tells open pages the moment a .lyn file, a view or a stylesheet changes, and
// every other request goes through to PHP. PHP's built-in server runs one request at a time, so it can't
// hold streams open itself; this binary does it instead, and PHP no longer scans the sources twice a second
// for each open tab.
//
//	lyn-hmr -listen 127.0.0.1:8080 -upstream 127.0.0.1:8081 -code ui -css public -- php -S 127.0.0.1:8081 router.php
//
// With a command after --, lyn-hmr starts it, waits for its port, and stops it on exit. `lyn serve` and
// `php artisan lyn:serve` run all of this for you. Without -upstream it serves only /_lyn/hmr, with CORS, for
// a page served elsewhere that points its lyn-hmr meta tag at it: from a local address, or an -origin.
package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net"
	"net/http"
	"net/http/httputil"
	"net/url"
	"os"
	"os/exec"
	"os/signal"
	"regexp"
	"strings"
	"syscall"
	"time"
)

var version = "dev"

const protocol = 1

type list []string

func (l *list) String() string     { return strings.Join(*l, ",") }
func (l *list) Set(v string) error { *l = append(*l, v); return nil }

func main() {
	os.Exit(run(os.Args[1:]))
}

func run(args []string) int {
	fs := flag.NewFlagSet("lyn-hmr", flag.ContinueOnError)
	listen := fs.String("listen", "127.0.0.1:8080", "address the browser connects to")
	upstream := fs.String("upstream", "", "the PHP server to pass other requests to (host:port or URL)")
	path := fs.String("path", "/_lyn/hmr", "URL path of the update stream")
	interval := fs.Duration("interval", 100*time.Millisecond, "how often to check the files")
	quiet := fs.Bool("quiet", false, "don't print the startup line")
	showVersion := fs.Bool("version", false, "print the version and exit")
	var origins list
	fs.Var(&origins, "origin", "an origin (https://app.example) whose pages may read the stream from elsewhere; repeatable")
	var watch Watch
	fs.Var((*list)(&watch.Code), "code", "a source directory (its .lyn files) or a file; repeatable")
	fs.Var((*list)(&watch.Views), "views", "a template directory (.php files); repeatable")
	fs.Var((*list)(&watch.CSS), "css", "a directory of stylesheets (.css files); repeatable")
	fs.Usage = func() {
		fmt.Fprintln(fs.Output(), "Usage: lyn-hmr [flags] [-- command that starts the upstream server]")
		fs.PrintDefaults()
	}
	if err := fs.Parse(args); err != nil {
		if errors.Is(err, flag.ErrHelp) {
			return 0
		}
		return 2
	}
	if *showVersion {
		fmt.Printf("lyn-hmr %s (protocol %d)\n", version, protocol)
		return 0
	}
	command := fs.Args()
	if len(watch.Code)+len(watch.Views)+len(watch.CSS) == 0 {
		return fail("nothing to watch: pass -code, -views or -css")
	}

	var target *url.URL
	if *upstream != "" {
		raw := *upstream
		if !strings.Contains(raw, "://") {
			raw = "http://" + raw
		}
		u, err := url.Parse(raw)
		if err != nil || u.Host == "" {
			return fail("bad -upstream " + *upstream)
		}
		target = u
	} else if len(command) > 0 {
		return fail("a command needs -upstream: the address it listens on")
	}

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	var child *exec.Cmd
	childDone := make(chan error, 1)
	if len(command) > 0 {
		child = exec.Command(command[0], command[1:]...)
		child.Stdout, child.Stderr = os.Stdout, os.Stderr
		child.Env = append(os.Environ(), "LYN_HMR_FORWARDED=1") // it can rely on X-Lyn-Forwarded: see proxy()
		if err := child.Start(); err != nil {
			return fail("can't start " + command[0] + ": " + err.Error())
		}
		go func() { childDone <- child.Wait() }()
		defer stopChild(child, childDone)
		if err := waitForPort(ctx, target.Host, childDone, 60*time.Second); err != nil {
			return fail(err.Error())
		}
	}

	base, _ := os.Getwd()
	snap := watch.Scan()
	hub := NewHub(Fingerprint{Code: snap.Code, CSS: snap.CSS}, target == nil, NewAccess(*listen, origins))

	mux := http.NewServeMux()
	mux.Handle(*path, hub)
	if target != nil {
		mux.Handle("/", proxy(target))
	}
	ln, err := net.Listen("tcp", *listen)
	if err != nil {
		return fail("can't listen on " + *listen + ": " + err.Error())
	}
	server := &http.Server{Handler: mux, ReadHeaderTimeout: 10 * time.Second}
	served := make(chan error, 1)
	go func() { served <- server.Serve(ln) }()
	if !*quiet {
		to := ""
		if target != nil {
			to = ", passing other requests to " + target.Host
		}
		fmt.Fprintf(os.Stderr, "[lyn-hmr] pushing updates at http://%s%s%s\n", ln.Addr(), *path, to)
	}

	go watchLoop(ctx, &watch, snap, *interval, func(next Snapshot, changed []string, timing *Timing) {
		n := hub.Publish(Fingerprint{Code: next.Code, CSS: next.CSS, Changed: changed, Timing: timing})
		fmt.Fprintf(os.Stderr, "[lyn-hmr] %s changed: updating %d %s (%.0f ms after the save)\n", summary(changed), n, plural(n, "page", "pages"), timing.Lag)
	}, base)

	code := 0
	select {
	case <-ctx.Done():
	case err := <-served:
		code = fail(err.Error())
	case err := <-childDone:
		childDone <- err // for stopChild
		if err != nil {
			code = 1
			if ee, ok := err.(*exec.ExitError); ok {
				code = ee.ExitCode()
			}
		}
	}
	shutdown, cancel := context.WithTimeout(context.Background(), 2*time.Second)
	defer cancel()
	_ = server.Shutdown(shutdown) // streams end when their requests' contexts do
	return code
}

func watchLoop(ctx context.Context, w *Watch, prev Snapshot, every time.Duration, publish func(Snapshot, []string, *Timing), base string) {
	tick := time.NewTicker(every)
	defer tick.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-tick.C:
		}
		scanStart := time.Now()
		next := w.Scan()
		scanned := time.Now()
		if next.Code == prev.Code && next.CSS == prev.CSS {
			continue
		}
		// Editors save in steps (write, rename, touch): wait until two scans agree.
		for i := 0; i < 10; i++ {
			time.Sleep(30 * time.Millisecond)
			again := w.Scan()
			if again.Code == next.Code && again.CSS == next.CSS {
				break
			}
			next = again
		}
		timing := &Timing{Scan: ms(scanned.Sub(scanStart)), Settle: ms(time.Since(scanned))}
		if newest := Newest(prev, next); !newest.IsZero() {
			timing.Lag = ms(time.Since(newest))
		}
		publish(next, Changed(prev, next, base), timing)
		prev = next
	}
}

// What proxies, CDNs and tunnels add to the requests they pass on (Lyn\Http\Request has the same list).
var forwardingHeader = regexp.MustCompile(`^(forwarded.*|via|x-forwarded.*|x-original-.+|cf-.+|cdn-loop|client-ip|true-client-ip` +
	`|(fly|fastly)-client-ip|do-connecting-ip|x-(real|client|cluster-client|remote|azure-client|envoy-external)-(ip|addr|address)` +
	`|x-(azure|appengine|vercel|envoy)-.+)$`)

// forwarded tells whether a request was passed on by a proxy or a tunnel before it got here.
func forwarded(h http.Header) bool {
	for name := range h {
		if forwardingHeader.MatchString(strings.ToLower(strings.ReplaceAll(name, "_", "-"))) {
			return true
		}
	}
	return false
}

func proxy(target *url.URL) http.Handler {
	return &httputil.ReverseProxy{
		Rewrite: func(r *httputil.ProxyRequest) {
			// A tunnel on this machine connects from 127.0.0.1 for visitors from anywhere, and the headers that
			// tell are replaced below: say so, for what only the developer may do (Lyn Admin's quick sign-in)
			passedOn := "0"
			if forwarded(r.In.Header) {
				passedOn = "1"
			}
			r.SetURL(target)
			r.Out.Host = r.In.Host // the app builds its URLs from the host the browser used
			// X-Forwarded-For is exactly the client's address: Rewrite drops any the client sent. Lyn's dev
			// router trusts it (HmrBinary::trustProxiedClient), so Lyn Studio's localhost-only check sees the
			// real client rather than this proxy's 127.0.0.1. Keep it that way.
			r.SetXForwarded()
			// PHP reads X_Forwarded_For as the same header, and the client's would win over the one set here
			for name := range r.Out.Header {
				plain := strings.ToLower(strings.ReplaceAll(name, "_", "-"))
				if strings.Contains(name, "_") && (strings.HasPrefix(plain, "x-forwarded-") || plain == "x-lyn-forwarded") {
					delete(r.Out.Header, name)
				}
			}
			r.Out.Header.Set("X-Lyn-Forwarded", passedOn)
		},
		FlushInterval: -1, // streamed responses reach the browser as PHP writes them
		ErrorHandler: func(w http.ResponseWriter, r *http.Request, err error) {
			w.Header().Set("Content-Type", "text/plain; charset=utf-8")
			w.WriteHeader(http.StatusBadGateway)
			fmt.Fprintf(w, "lyn-hmr: the PHP server at %s didn't answer: %v\n", target.Host, err)
		},
	}
}

func waitForPort(ctx context.Context, host string, exited chan error, limit time.Duration) error {
	deadline := time.Now().Add(limit)
	for {
		conn, err := net.DialTimeout("tcp", host, 200*time.Millisecond)
		if err == nil {
			conn.Close()
			return nil
		}
		select {
		case err := <-exited:
			exited <- err
			return fmt.Errorf("the server command exited before listening on %s", host)
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(50 * time.Millisecond):
		}
		if time.Now().After(deadline) {
			return fmt.Errorf("nothing listens on %s after %s", host, limit)
		}
	}
}

// stopChild ends the upstream server: Ctrl+C usually reached it already; else interrupt it, then kill it.
func stopChild(child *exec.Cmd, done chan error) {
	select {
	case err := <-done:
		done <- err
		return
	default:
	}
	if err := child.Process.Signal(os.Interrupt); err != nil { // Windows can't send it: kill
		_ = child.Process.Kill()
	}
	select {
	case <-done:
	case <-time.After(3 * time.Second):
		_ = child.Process.Kill()
		<-done
	}
}

func summary(changed []string) string {
	switch len(changed) {
	case 0:
		return "a file"
	case 1:
		return changed[0]
	default:
		return fmt.Sprintf("%s and %d more", changed[0], len(changed)-1)
	}
}

func plural(n int, one, many string) string {
	if n == 1 {
		return one
	}
	return many
}

func fail(msg string) int {
	fmt.Fprintln(os.Stderr, "[lyn-hmr] "+msg)
	return 1
}
