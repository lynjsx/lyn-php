package main

import (
	"net"
	"net/http"
	"net/netip"
	"regexp"
	"strings"
)

// addressHeaders are where proxies name the visitor's address. PHP's LocalVisitor reads the same ones.
var addressHeaders = map[string]bool{
	"x-forwarded-for": true, "x-real-ip": true, "cf-connecting-ip": true, "true-client-ip": true,
	"x-client-ip": true, "x-cluster-client-ip": true, "fly-client-ip": true,
}

var forwardedFor = regexp.MustCompile(`(?i)(?:^|[;,])\s*for\s*=\s*("[^"]*"|[^;,\s]*)`)

// visitor is the address PHP should take the request to come from: the one that connected, or, when that is this
// computer, the one a header says it connects for. A tunnel (ngrok, cloudflared, a forwarded port) runs on this
// computer, so its connection alone would make its visitors local, and Lyn Studio is open to local visitors. A
// header can only make a visitor less local: one who connects from elsewhere is that address whatever it sends.
// "unknown" when a header names no address; PHP takes that as not local either.
func visitor(r *http.Request) string {
	peer, _, err := net.SplitHostPort(r.RemoteAddr)
	if err != nil {
		peer = r.RemoteAddr
	}
	if !isLoopback(peer) {
		return peer
	}
	for name, values := range r.Header {
		key := strings.ToLower(strings.ReplaceAll(name, "_", "-"))
		for _, value := range values {
			var hops []string
			switch {
			case addressHeaders[key]:
				hops = strings.Split(value, ",")
			case key == "forwarded":
				for _, m := range forwardedFor.FindAllStringSubmatch(value, -1) {
					hops = append(hops, m[1])
				}
			case key == "x-forwarded-host":
				for _, h := range strings.Split(value, ",") {
					h = hostName(strings.Trim(h, " \t\""))
					if h != "" && h != "localhost" && !strings.HasSuffix(h, ".localhost") && !isLoopback(h) && h != hostName(r.Host) {
						return "unknown"
					}
				}
			}
			for i := len(hops) - 1; i >= 0; i-- {
				hop := hostName(strings.Trim(hops[i], " \t\""))
				if hop == "" || isLoopback(hop) {
					continue
				}
				if _, err := netip.ParseAddr(hop); err != nil {
					return "unknown"
				}
				return hop
			}
		}
	}
	return peer
}

func isLoopback(address string) bool {
	ip, err := netip.ParseAddr(address)
	return err == nil && ip.Unmap().IsLoopback()
}
