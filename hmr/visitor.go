package main

import (
	"net"
	"net/http"
	"net/netip"
	"regexp"
	"slices"
	"sort"
	"strings"
)

// addressHeaders are where proxies name the visitor's address, the ones they are likeliest to write themselves first.
// After these comes any other whose name ends like one of them (X-Original-Forwarded-For), as in PHP's LocalVisitor.
var addressHeaders = []string{"x-forwarded-for", "x-real-ip", "cf-connecting-ip", "true-client-ip", "x-client-ip",
	"x-cluster-client-ip", "fly-client-ip"}

// forwardedPair is one name=value of a Forwarded header (RFC 7239), with what separates it from the one before.
var forwardedPair = regexp.MustCompile("^[ \\t;,]*(?:([\\w!#$%&'*+.^`|~-]+)[ \\t]*=[ \\t]*(\"(?:[^\"\\\\]|\\\\.)*\"|[^\\s;,\"\\\\]+)[ \\t]*([;,]|$)|$)")
var addressName = regexp.MustCompile(`(?:forwarded-for|real-ip|connecting-ip|client-ip)$`)
var escaped = regexp.MustCompile(`\\(.)`)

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
	for _, name := range append(append([]string{}, addressHeaders...), others(sent)...) {
		for _, value := range sent[name] {
			if v := elsewhere(strings.Split(value, ",")); v != "" {
				return v
			}
		}
	}
	var hosts []string
	for _, value := range sent["forwarded"] {
		hops, names, ok := forwarded(value)
		if v := elsewhere(hops); v != "" {
			return v
		}
		if !ok {
			return "unknown"
		}
		hosts = append(hosts, names...)
	}
	for _, value := range sent["x-forwarded-host"] {
		hosts = append(hosts, strings.Split(value, ",")...)
	}
	for _, h := range hosts {
		h = unquoted(h)
		if h == "" {
			continue
		}
		h = hostName(h)
		if h != "localhost" && !strings.HasSuffix(h, ".localhost") && !isLoopback(h) && h != hostName(r.Host) {
			return "unknown"
		}
	}
	return peer
}

// others are the headers of a request that name an address and aren't in addressHeaders, in a fixed order.
func others(sent map[string][]string) (names []string) {
	for name := range sent {
		if addressName.MatchString(name) && !slices.Contains(addressHeaders, name) {
			names = append(names, name)
		}
	}
	sort.Strings(names)
	return names
}

// elsewhere is the last of these addresses that isn't this computer's, "unknown" if that is no address, or "".
func elsewhere(hops []string) string {
	for i := len(hops) - 1; i >= 0; i-- {
		hop := unquoted(hops[i])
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

// forwarded gives the for= and host= values of a Forwarded header. Not ok: it isn't one. Text after an address or a quote
// left open could be what a visitor sent to hide what the proxy added after it.
func forwarded(value string) (hops, hosts []string, ok bool) {
	for value != "" {
		m := forwardedPair.FindStringSubmatch(value)
		if m == nil {
			return hops, hosts, false
		}
		given := escaped.ReplaceAllString(m[2], "$1")
		switch strings.ToLower(m[1]) {
		case "for":
			if strings.Trim(given, " \t\"") == "" {
				given = "unknown"
			}
			hops = append(hops, given)
		case "host":
			hosts = append(hosts, given)
		}
		value = value[len(m[0]):]
	}
	return hops, hosts, true
}

// unquoted is value without the white space around it and one pair of quotes. A quote that has no other stays: that is
// no address.
func unquoted(value string) string {
	value = strings.Trim(value, " \t")
	if len(value) > 1 && value[0] == '"' && value[len(value)-1] == '"' {
		return strings.Trim(value[1:len(value)-1], " \t")
	}
	return value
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
