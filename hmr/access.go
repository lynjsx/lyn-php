package main

import (
	"net"
	"net/http"
	"net/url"
	"os"
	"regexp"
	"strings"
)

// Access decides who may read the update stream: it names the files being edited, and any website open in the same
// browser can send requests to 127.0.0.1.
type Access struct {
	hosts   map[string]bool // extra Host names: the one listened on, and LYN_STUDIO_HOSTS
	origins map[string]bool // extra origins of pages served elsewhere (-origin)
}

func NewAccess(listen string, origins []string) *Access {
	a := &Access{hosts: map[string]bool{}, origins: map[string]bool{}}
	for _, name := range append(strings.Split(os.Getenv("LYN_STUDIO_HOSTS"), ","), hostName(listen)) {
		if name = strings.ToLower(strings.TrimSpace(name)); name != "" {
			a.hosts[name] = true
		}
	}
	for _, origin := range origins {
		a.origins[strings.ToLower(strings.TrimRight(origin, "/"))] = true
	}
	return a
}

// allowedHost refuses names a website can point at 127.0.0.1 (DNS rebinding), with which its pages would count as
// the same origin. localhost and .test names aren't in public DNS, and an IP address can't be rebound.
func (a *Access) allowedHost(host string) bool {
	name := hostName(host)
	return local(name) || net.ParseIP(name) != nil || a.hosts[name]
}

// allowedOrigin: pages of this server itself, of local servers on other ports, and those given with -origin.
func (a *Access) allowedOrigin(origin, host string) bool {
	u, err := url.Parse(origin)
	if err != nil || u.Host == "" {
		return false // "null": a sandboxed frame, a local file
	}
	if strings.EqualFold(u.Host, host) || a.origins[strings.ToLower(origin)] {
		return true
	}
	name := hostName(u.Host)
	ip := net.ParseIP(name)
	return local(name) || (ip != nil && ip.IsLoopback())
}

// refuse says why a request isn't answered, or "".
func (a *Access) refuse(r *http.Request) string {
	if !a.allowedHost(r.Host) {
		return "this Host isn't allowed; add it to LYN_STUDIO_HOSTS"
	}
	if origin := r.Header.Get("Origin"); origin != "" {
		if !a.allowedOrigin(origin, r.Host) {
			return "this origin isn't allowed; pass it with -origin"
		}
	} else if r.Header.Get("Sec-Fetch-Site") == "cross-site" {
		return "not for other sites"
	}
	return ""
}

func local(name string) bool {
	return name == "localhost" || strings.HasSuffix(name, ".localhost") || strings.HasSuffix(name, ".test")
}

// hostAndPort is a name or address, or an IPv6 address in brackets, and maybe a port.
var hostAndPort = regexp.MustCompile(`^(?:\[([^\[\]]*:[^\[\]]*)\]|([^:\[\]]*))(?::\d*)?$`)

// hostName is a Host without its port and brackets, in lower case. What is no such thing stays as it is and names
// nothing: localhost:80@evil.test isn't localhost, and [::1].evil.test isn't ::1.
func hostName(host string) string {
	if m := hostAndPort.FindStringSubmatch(host); m != nil {
		host = m[1] + m[2]
	}
	return strings.ToLower(strings.TrimSuffix(host, "."))
}
