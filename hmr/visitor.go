package main

import (
	"net"
	"net/http"
	"net/netip"
	"regexp"
	"sort"
	"strings"
)

// addressHeaders are where proxies name the visitor's address, the ones they are likeliest to write themselves first.
// PHP's LocalVisitor reads the same ones.
var addressHeaders = []string{"x-forwarded-for", "x-real-ip", "cf-connecting-ip", "true-client-ip", "x-client-ip",
	"x-cluster-client-ip", "fly-client-ip"}

var forwardedFor = regexp.MustCompile(`(?i)(?:^|[;,])\s*for\s*=\s*("[^"]*"|[^;,\s]*)`)
var forwardedHost = regexp.MustCompile(`(?i)(?:^|[;,])\s*host\s*=\s*("[^"]*"|[^;,\s]*)`)

// visitor is the address PHP should take the request to come from: the one that connected, or, when that is this
// computer, the one a header says it connects for. A tunnel (ngrok, cloudflared) runs on this computer, so its
// connection alone would make its visitors local, and Lyn Studio is open to local visitors. A header can only make a
// visitor less local: one who connects from elsewhere is that address whatever it sends. "unknown" when a header
// says it is someone else but not at which address; PHP takes that as not local either.
func visitor(r *http.Request) string {
	peer, _, err := net.SplitHostPort(r.RemoteAddr)
	if err != nil {
		peer = r.RemoteAddr
	}
	if !isLoopback(peer) {
		return peer
	}
	sent := map[string][]string{}
	names := make([]string, 0, len(r.Header))
	for name := range r.Header {
		names = append(names, name)
	}
	// In a fixed order, so that a visitor who adds a header doesn't get another address on some requests. The plain
	// spelling, which a proxy writes, before X_Forwarded_For
	sort.Slice(names, func(i, j int) bool {
		if a, b := isPlain(names[i]), isPlain(names[j]); a != b {
			return a
		}
		return names[i] < names[j]
	})
	for _, name := range names {
		sent[phpName(name)] = append(sent[phpName(name)], r.Header[name]...)
	}
	for _, name := range addressHeaders {
		for _, value := range sent[name] {
			if v := elsewhere(strings.Split(value, ",")); v != "" {
				return v
			}
		}
	}
	for _, value := range sent["forwarded"] {
		var hops []string
		for _, m := range forwardedFor.FindAllStringSubmatch(value, -1) {
			hops = append(hops, m[1])
		}
		if v := elsewhere(hops); v != "" {
			return v
		}
	}
	var hosts []string
	for _, value := range sent["x-forwarded-host"] {
		hosts = append(hosts, strings.Split(value, ",")...)
	}
	for _, value := range sent["forwarded"] {
		for _, m := range forwardedHost.FindAllStringSubmatch(value, -1) {
			hosts = append(hosts, m[1])
		}
	}
	for _, h := range hosts {
		h = hostName(strings.Trim(h, " \t\""))
		if h != "" && h != "localhost" && !strings.HasSuffix(h, ".localhost") && !isLoopback(h) && h != hostName(r.Host) {
			return "unknown"
		}
	}
	return peer
}

// elsewhere is the last of these addresses that isn't this computer's, "unknown" if that is no address, or "".
func elsewhere(hops []string) string {
	for i := len(hops) - 1; i >= 0; i-- {
		hop := strings.Trim(hops[i], " \t\"")
		if hop == "" {
			continue
		}
		ip, err := netip.ParseAddr(strings.TrimSuffix(strings.TrimPrefix(hop, "["), "]"))
		if err != nil {
			var port netip.AddrPort
			port, err = netip.ParseAddrPort(hop)
			ip = port.Addr()
		}
		if err != nil {
			return "unknown"
		}
		if !ip.Unmap().IsLoopback() {
			return ip.String()
		}
	}
	return ""
}

func isLoopback(address string) bool {
	ip, err := netip.ParseAddr(address)
	return err == nil && ip.Unmap().IsLoopback()
}

// phpName is the name under which PHP sees a header, with dashes: $_SERVER has one HTTP_X_FORWARDED_FOR for
// X-Forwarded-For, X_Forwarded_For and X.Forwarded.For.
func phpName(name string) string {
	return strings.Map(func(r rune) rune {
		if r >= 'a' && r <= 'z' || r >= '0' && r <= '9' {
			return r
		}
		return '-'
	}, strings.ToLower(name))
}

func isPlain(name string) bool { return phpName(name) == strings.ToLower(name) }
