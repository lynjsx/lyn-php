package main

import (
	"crypto/sha256"
	"encoding/hex"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"
)

// skipDirs hold many files and never sources or stylesheets worth watching.
var skipDirs = map[string]bool{"node_modules": true, "vendor": true, ".git": true, "storage": true, ".lyn-cache": true}

// maxFiles bounds a scan, the way the PHP endpoint does.
const maxFiles = 5000

// Watch says what to look at. A path in Code may be a directory (its .lyn and .lphp files) or a single file;
// Views are template directories (.php, Blade included); CSS are public directories (.css).
type Watch struct {
	Code  []string
	Views []string
	CSS   []string

	// Content hashes by path. Some file systems keep coarse times (whole or even two seconds on some
	// network and USB drives), so a save soon after another that keeps the size would look unchanged: a file
	// saved in the last `recent` is hashed again, older ones keep the hash they had.
	hashes map[string]hashed
}

type hashed struct {
	stamp string
	hash  string
}

const recent = 3 * time.Second

// Snapshot is one scan: each file's mtime and size, and a fingerprint of the code and the stylesheets.
type Snapshot struct {
	Code  string
	CSS   string
	files map[string]string
}

// Fingerprint is what the browser receives.
type Fingerprint struct {
	Code    string   `json:"code"`
	CSS     string   `json:"css"`
	Changed []string `json:"changed,omitempty"`
	Timing  *Timing  `json:"timing,omitempty"`
}

// Timing says how long the binary took to tell the browser, in milliseconds: Lag from the save (the newest
// changed file's time) to sending, Scan for the scan that saw it, Settle waiting for the save to finish.
type Timing struct {
	Lag    float64 `json:"lag"`
	Scan   float64 `json:"scan"`
	Settle float64 `json:"settle"`
}

// Newest is the latest modification time among the files that differ between two snapshots.
func Newest(before, after Snapshot) time.Time {
	var newest time.Time
	for p, entry := range after.files {
		if before.files[p] == entry {
			continue
		}
		if ns, err := strconv.ParseInt(entry[:strings.IndexByte(entry, ':')], 10, 64); err == nil {
			if t := time.Unix(0, ns); t.After(newest) {
				newest = t
			}
		}
	}
	return newest
}

func ms(d time.Duration) float64 { return float64(d.Microseconds()) / 1000 }

func (w *Watch) Scan() Snapshot {
	if w.hashes == nil {
		w.hashes = map[string]hashed{}
	}
	files := map[string]string{}
	var code, css []string
	for _, p := range w.Code {
		w.scanPath(p, []string{".lyn", ".lphp"}, files, &code)
	}
	for _, p := range w.Views {
		w.scanPath(p, []string{".php"}, files, &code)
	}
	for _, p := range w.CSS {
		w.scanPath(p, []string{".css"}, files, &css)
	}
	for p := range w.hashes {
		if _, ok := files[p]; !ok {
			delete(w.hashes, p)
		}
	}
	return Snapshot{Code: hash(code), CSS: hash(css), files: files}
}

func (w *Watch) scanPath(root string, exts []string, files map[string]string, out *[]string) {
	info, err := os.Stat(root)
	if err != nil {
		*out = append(*out, root+":missing")
		return
	}
	if !info.IsDir() {
		w.add(root, info, files, out)
		return
	}
	count := 0
	_ = filepath.WalkDir(root, func(path string, d fs.DirEntry, err error) error {
		if err != nil {
			return nil // a file removed during the scan
		}
		if d.IsDir() {
			if path != root && skipDirs[d.Name()] {
				return filepath.SkipDir
			}
			return nil
		}
		if count >= maxFiles {
			return filepath.SkipAll
		}
		if !hasExt(d.Name(), exts) {
			return nil
		}
		fi, err := d.Info()
		if err != nil {
			return nil
		}
		count++
		w.add(path, fi, files, out)
		return nil
	})
}

func (w *Watch) add(path string, fi fs.FileInfo, files map[string]string, out *[]string) {
	stamp := strconv.FormatInt(fi.ModTime().UnixNano(), 10) + ":" + strconv.FormatInt(fi.Size(), 10)
	h, ok := w.hashes[path]
	if !ok || h.stamp != stamp || time.Since(fi.ModTime()) < recent {
		h = hashed{stamp: stamp, hash: hashFile(path)}
		w.hashes[path] = h
	}
	entry := stamp + ":" + h.hash
	files[path] = entry
	*out = append(*out, path+":"+entry)
}

func hashFile(path string) string {
	f, err := os.Open(path)
	if err != nil {
		return "unreadable"
	}
	defer f.Close()
	sum := sha256.New()
	if _, err := io.Copy(sum, f); err != nil {
		return "unreadable"
	}
	return hex.EncodeToString(sum.Sum(nil)[:8])
}

func hasExt(name string, exts []string) bool {
	ext := strings.ToLower(filepath.Ext(name))
	for _, e := range exts {
		if ext == e {
			return true
		}
	}
	return false
}

func hash(entries []string) string {
	sort.Strings(entries)
	sum := sha256.Sum256([]byte(strings.Join(entries, "\n")))
	return hex.EncodeToString(sum[:8])
}

// Changed lists the files added, edited or removed between two snapshots, relative to base.
func Changed(before, after Snapshot, base string) []string {
	var out []string
	for p, stamp := range after.files {
		if before.files[p] != stamp {
			out = append(out, display(p, base))
		}
	}
	for p := range before.files {
		if _, ok := after.files[p]; !ok {
			out = append(out, display(p, base))
		}
	}
	sort.Strings(out)
	return out
}

func display(path, base string) string {
	if base != "" {
		if rel, err := filepath.Rel(base, path); err == nil && !strings.HasPrefix(rel, "..") {
			return filepath.ToSlash(rel)
		}
	}
	return filepath.ToSlash(path)
}
