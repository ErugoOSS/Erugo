// A loopback-only streaming proxy that paces request bodies, not responses.
// Rate decisions are made by Erugo using server-owned upload sessions.
package main

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net/http"
	"net/http/httputil"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"time"
)

type policy struct {
	Key  string `json:"key"`
	Rate int64  `json:"bytes_per_second"`
}
type slot struct {
	next time.Time
	last time.Time
}
type scheduler struct {
	mu        sync.Mutex
	slots     map[string]slot
	lastSweep time.Time
	metrics   proxyMetrics
}

// Per-process counters; contain no IDs, URLs or credentials.
type proxyMetrics struct {
	requests atomic.Uint64
	active   atomic.Int64
	bytes    atomic.Uint64
	limited  atomic.Uint64
	locks    atomic.Uint64
	guards   atomic.Uint64
	policies atomic.Uint64
}

type measuredBody struct {
	io.ReadCloser
	count *atomic.Uint64
}

func (b *measuredBody) Read(buf []byte) (int, error) {
	n, err := b.ReadCloser.Read(buf)
	if n > 0 {
		b.count.Add(uint64(n))
	}
	return n, err
}

func (m *proxyMetrics) snapshot() map[string]any {
	return map[string]any{"timestamp": time.Now().Unix(), "requests": m.requests.Load(), "active_requests": m.active.Load(), "body_bytes_read": m.bytes.Load(), "limited_requests": m.limited.Load(), "lock_rejections": m.locks.Load(), "guard_failures": m.guards.Load(), "policy_failures": m.policies.Load()}
}
func (m *proxyMetrics) write(path string) error {
	dir := filepath.Dir(path)
	if err := os.MkdirAll(dir, 0700); err != nil {
		return err
	}
	f, err := os.CreateTemp(dir, ".tus-metrics-")
	if err != nil {
		return err
	}
	defer os.Remove(f.Name())
	if err = json.NewEncoder(f).Encode(m.snapshot()); err != nil {
		f.Close()
		return err
	}
	if err = f.Close(); err != nil {
		return err
	}
	return os.Rename(f.Name(), path)
}

func (s *scheduler) wait(ctx context.Context, key string, n int, rate int64) error {
	if rate <= 0 || n <= 0 {
		return nil
	}
	s.mu.Lock()
	now := time.Now()
	if now.Sub(s.lastSweep) > time.Minute {
		for k, v := range s.slots {
			if now.Sub(v.last) > 10*time.Minute && v.next.Before(now) {
				delete(s.slots, k)
			}
		}
		s.lastSweep = now
	}
	v := s.slots[key]
	if v.next.Before(now) {
		v.next = now
	}
	v.next = v.next.Add(time.Duration(float64(n) / float64(rate) * float64(time.Second)))
	v.last = now
	s.slots[key] = v
	delay := time.Until(v.next)
	s.mu.Unlock()
	timer := time.NewTimer(delay)
	defer timer.Stop()
	select {
	case <-ctx.Done():
		return ctx.Err()
	case <-timer.C:
		return nil
	}
}

type pacedBody struct {
	io.ReadCloser
	ctx context.Context
	p   policy
	s   *scheduler
}

func (b *pacedBody) Read(buf []byte) (int, error) {
	// At most a tenth of a second of bytes per reservation, with a 32KiB cap.
	limit := b.p.Rate / 10
	if limit < 1 {
		limit = 1
	}
	if limit > 32768 {
		limit = 32768
	}
	if int64(len(buf)) > limit {
		buf = buf[:int(limit)]
	}
	n, err := b.ReadCloser.Read(buf)
	if n > 0 {
		if e := b.s.wait(b.ctx, b.p.Key, n, b.p.Rate); e != nil {
			return 0, e
		}
	}
	return n, err
}

var uploadID = regexp.MustCompile(`^[a-fA-F0-9]+$`)

func lookup(ctx context.Context, client *http.Client, endpoint, secret, id, jwt string, guard ...bool) (policy, error) {
	var p policy
	payload := map[string]string{}
	if id != "" {
		payload["upload_id"] = id
	} else {
		payload["jwt"] = jwt
	}
	if len(guard) > 0 && guard[0] {
		payload["guard_only"] = "1"
	}
	body, _ := json.Marshal(payload)
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, endpoint, bytes.NewReader(body))
	if err != nil {
		return p, err
	}
	req.SetBasicAuth("tusd", secret)
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	res, err := client.Do(req)
	if err != nil {
		return p, err
	}
	defer res.Body.Close()
	if res.StatusCode != 200 {
		return p, fmt.Errorf("rate policy status %d", res.StatusCode)
	}
	if err = json.NewDecoder(io.LimitReader(res.Body, 4096)).Decode(&p); err != nil {
		return p, err
	}
	if p.Key == "" || p.Rate < 0 || p.Rate > 125000000 {
		return p, fmt.Errorf("invalid rate policy")
	}
	return p, nil
}
func handler(proxy http.Handler, client *http.Client, endpoint, secret string, s *scheduler, lockDir string) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		s.metrics.requests.Add(1)
		s.metrics.active.Add(1)
		defer s.metrics.active.Add(-1)
		ids := []string{}
		if r.Method == http.MethodPatch || r.Method == http.MethodDelete {
			ids = append(ids, strings.TrimPrefix(r.URL.Path, "/files/"))
		}
		// A final tus concatenation reads partial bytes, so it must also
		// exclude retention cleanup and cancellation while those bytes are in use.
		if r.Method == http.MethodPost && strings.HasPrefix(r.Header.Get("Upload-Concat"), "final;") {
			seen := map[string]bool{}
			for _, raw := range strings.Fields(strings.TrimPrefix(r.Header.Get("Upload-Concat"), "final;")) {
				u, err := url.Parse(raw)
				if err != nil {
					http.Error(w, "Invalid partial upload", 400)
					return
				}
				id := filepath.Base(u.Path)
				if !seen[id] {
					ids = append(ids, id)
					seen[id] = true
				}
			}
		}
		sort.Strings(ids)
		hasBody := r.Body != nil && r.Body != http.NoBody && r.ContentLength != 0
		for _, id := range ids {
			if !uploadID.MatchString(id) || len(id) > 128 {
				http.Error(w, "Invalid upload ID", 400)
				return
			}
			if err := os.MkdirAll(lockDir, 0700); err != nil {
				http.Error(w, "Upload lock unavailable", 503)
				return
			}
			file, err := os.OpenFile(filepath.Join(lockDir, fmt.Sprintf("%x", sha256.Sum256([]byte("upload:"+id)))), os.O_CREATE|os.O_RDWR, 0600)
			if err != nil {
				http.Error(w, "Upload lock unavailable", 503)
				return
			}
			defer file.Close()
			if err = syscall.Flock(int(file.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
				w.Header().Set("Retry-After", "2")
				w.Header().Set("Tus-Resumable", "1.0.0")
				s.metrics.locks.Add(1)
				http.Error(w, "Upload is busy", 423)
				return
			}
			defer syscall.Flock(int(file.Fd()), syscall.LOCK_UN)
			// PATCH with a body already checks the persistent guard in lookup.
			if r.Method != http.MethodPatch || !hasBody {
				if _, err := lookup(r.Context(), client, endpoint, secret, id, "", true); err != nil {
					w.Header().Set("Retry-After", "2")
					w.Header().Set("Tus-Resumable", "1.0.0")
					s.metrics.guards.Add(1)
					http.Error(w, "Upload recovery or guard unavailable; retry", 503)
					return
				}
			}
		}
		// POST creation-with-upload and PATCH are the only tus byte-bearing methods.
		// Ordinary bodyless creation and concatenation stay on the maintainer path.
		if (r.Method == http.MethodPost || r.Method == http.MethodPatch) && r.Body != nil && r.Body != http.NoBody && r.ContentLength != 0 {
			id := ""
			jwt := ""
			if r.Method == http.MethodPatch {
				id = strings.TrimPrefix(r.URL.Path, "/files/")
				if !uploadID.MatchString(id) {
					http.Error(w, "Invalid upload ID", 400)
					return
				}
			} else {
				jwt = strings.TrimPrefix(r.Header.Get("Authorization"), "Bearer ")
			}
			p, err := lookup(r.Context(), client, endpoint, secret, id, jwt)
			if err != nil {
				w.Header().Set("Retry-After", "2")
				w.Header().Set("Tus-Resumable", "1.0.0")
				s.metrics.policies.Add(1)
				http.Error(w, "Upload rate policy unavailable; retry", 503)
				return
			}
			if p.Rate > 0 {
				s.metrics.limited.Add(1)
				r.Body = &pacedBody{ReadCloser: r.Body, ctx: r.Context(), p: p, s: s}
			}
		}
		if hasBody && (r.Method == http.MethodPost || r.Method == http.MethodPatch) {
			r.Body = &measuredBody{ReadCloser: r.Body, count: &s.metrics.bytes}
		}
		proxy.ServeHTTP(w, r)
	})
}
func main() {
	secret := os.Getenv("TUSD_HOOK_SECRET")
	if secret == "" {
		log.Fatal("Missing internal tus hook secret")
	}
	target, _ := url.Parse("http://127.0.0.1:8080")
	proxy := httputil.NewSingleHostReverseProxy(target)
	proxy.FlushInterval = -1
	// Caddy already supplies the external host and protocol; don't rewrite them.
	proxy.Transport = &http.Transport{Proxy: nil, MaxIdleConnsPerHost: 32, ResponseHeaderTimeout: 25 * time.Minute}
	s := &scheduler{slots: make(map[string]slot)}
	go func() {
		ticker := time.NewTicker(30 * time.Second)
		defer ticker.Stop()
		for {
			if err := s.metrics.write("/var/www/html/storage/app/private/operations/tus-proxy.json"); err != nil {
				log.Printf("Tus metrics unavailable: %v", err)
			}
			<-ticker.C
		}
	}()
	client := &http.Client{Timeout: 5 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	server := &http.Server{Addr: "127.0.0.1:8081", Handler: handler(proxy, client, "http://127.0.0.1/api/tusd-hooks/rate", secret, s, "/var/www/html/storage/app/private/finalization-locks"), ReadHeaderTimeout: 10 * time.Second, IdleTimeout: 60 * time.Second, MaxHeaderBytes: 1 << 20}
	log.Fatal(server.ListenAndServe())
}
