package main

import (
	"bytes"
	"context"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
	"time"
)

func TestPacingAggregate(t *testing.T) {
	s := &scheduler{slots: map[string]slot{}}
	start := time.Now()
	var wg sync.WaitGroup
	for i := 0; i < 2; i++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			b := &pacedBody{ReadCloser: io.NopCloser(bytes.NewReader(make([]byte, 100))), ctx: context.Background(), p: policy{Key: "same", Rate: 1000}, s: s}
			if n, e := io.Copy(io.Discard, b); e != nil || n != 100 {
				t.Errorf("read %d %v", n, e)
			}
		}()
	}
	wg.Wait()
	if time.Since(start) < 185*time.Millisecond {
		t.Fatal("aggregate cap not enforced")
	}
}
func TestPolicyAndBytes(t *testing.T) {
	calls := 0
	rate := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		calls++
		u, p, ok := r.BasicAuth()
		if !ok || u != "tusd" || p != "secret" {
			t.Error("missing internal secret")
		}
		b, _ := io.ReadAll(r.Body)
		if !strings.Contains(string(b), "abc123") {
			t.Errorf("wrong ID %s", b)
		}
		io.WriteString(w, `{"key":"user-1","bytes_per_second":0}`)
	}))
	defer rate.Close()
	upstream := http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		b, _ := io.ReadAll(r.Body)
		if string(b) != "unchanged" {
			t.Error("changed bytes")
		}
		w.WriteHeader(204)
	})
	h := handler(upstream, rate.Client(), rate.URL, "secret", &scheduler{slots: map[string]slot{}}, t.TempDir())
	w := httptest.NewRecorder()
	h.ServeHTTP(w, httptest.NewRequest("PATCH", "/files/abc123", strings.NewReader("unchanged")))
	if w.Code != 204 || calls != 1 {
		t.Fatalf("status %d calls %d", w.Code, calls)
	}
}
func TestFailClosed(t *testing.T) {
	rate := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.WriteHeader(503) }))
	defer rate.Close()
	h := handler(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { t.Fatal("forwarded unverified body") }), rate.Client(), rate.URL, "secret", &scheduler{slots: map[string]slot{}}, t.TempDir())
	w := httptest.NewRecorder()
	h.ServeHTTP(w, httptest.NewRequest("PATCH", "/files/abc123", strings.NewReader("test")))
	if w.Code != 503 {
		t.Fatal(w.Code)
	}
}
func TestCancellation(t *testing.T) {
	s := &scheduler{slots: map[string]slot{}}
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	if s.wait(ctx, "x", 100, 100) == nil {
		t.Fatal("not cancelled")
	}
}

func TestCreationWithUpload(t *testing.T) {
	rate := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		b, _ := io.ReadAll(r.Body)
		if !strings.Contains(string(b), `"jwt":"access-token"`) {
			t.Error("creation policy did not receive user token")
		}
		io.WriteString(w, `{"key":"user-1","bytes_per_second":1000}`)
	}))
	defer rate.Close()
	upstream := http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		b, _ := io.ReadAll(r.Body)
		if len(b) != 100 {
			t.Error("creation lost body bytes")
		}
		w.WriteHeader(201)
	})
	h := handler(upstream, rate.Client(), rate.URL, "secret", &scheduler{slots: map[string]slot{}}, t.TempDir())
	req := httptest.NewRequest("POST", "/files/", bytes.NewReader(make([]byte, 100)))
	req.Header.Set("Authorization", "Bearer access-token")
	w := httptest.NewRecorder()
	start := time.Now()
	h.ServeHTTP(w, req)
	if w.Code != 201 || time.Since(start) < 90*time.Millisecond {
		t.Fatal("creation-with-upload not paced")
	}
}

func TestUploadLockRejectsConcurrentWrite(t *testing.T) {
	dir := t.TempDir()
	rate := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		io.WriteString(w, `{"key":"user-1","bytes_per_second":0}`)
	}))
	defer rate.Close()
	entered, release, done := make(chan struct{}), make(chan struct{}), make(chan struct{})
	upstream := http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { close(entered); <-release; w.WriteHeader(204) })
	h := handler(upstream, rate.Client(), rate.URL, "secret", &scheduler{slots: map[string]slot{}}, dir)
	go func() {
		h.ServeHTTP(httptest.NewRecorder(), httptest.NewRequest("PATCH", "/files/abc123", strings.NewReader("x")))
		close(done)
	}()
	<-entered
	w := httptest.NewRecorder()
	h.ServeHTTP(w, httptest.NewRequest("DELETE", "/files/abc123", nil))
	close(release)
	<-done
	if w.Code != 423 {
		t.Fatalf("concurrent DELETE not excluded: %d", w.Code)
	}
}

func TestJournalGuardBlocksCancellationAndConcatenation(t *testing.T) {
	rate := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		b, _ := io.ReadAll(r.Body)
		if !strings.Contains(string(b), `"guard_only":"1"`) {
			t.Error("missing guard flag")
		}
		w.WriteHeader(409)
	}))
	defer rate.Close()
	s := &scheduler{slots: map[string]slot{}}
	h := handler(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { t.Fatal("guarded upload forwarded") }), rate.Client(), rate.URL, "secret", s, t.TempDir())
	for _, req := range []*http.Request{httptest.NewRequest("DELETE", "/files/abc123", nil), httptest.NewRequest("POST", "/files/", nil)} {
		if req.Method == "POST" {
			req.Header.Set("Upload-Concat", "final;https://example.test/files/abc123 https://example.test/files/def456")
		}
		w := httptest.NewRecorder()
		h.ServeHTTP(w, req)
		if w.Code != 503 {
			t.Fatalf("expected retryable guard failure, got %d", w.Code)
		}
	}
	if s.metrics.guards.Load() != 2 || s.metrics.active.Load() != 0 {
		t.Fatal("incorrect guard metrics")
	}
}

func TestConcatenationPassesWhenGuardClear(t *testing.T) {
	calls := 0
	rate := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		calls++
		io.WriteString(w, `{"key":"guard","bytes_per_second":0}`)
	}))
	defer rate.Close()
	h := handler(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.WriteHeader(201) }), rate.Client(), rate.URL, "secret", &scheduler{slots: map[string]slot{}}, t.TempDir())
	req := httptest.NewRequest("POST", "/files/", nil)
	req.Header.Set("Upload-Concat", "final;https://example.test/files/abc123 https://example.test/files/def456")
	w := httptest.NewRecorder()
	h.ServeHTTP(w, req)
	if w.Code != 201 || calls != 2 {
		t.Fatalf("concat status %d, guards %d", w.Code, calls)
	}
}

func TestBodyAndRequestMetrics(t *testing.T) {
	rate := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		io.WriteString(w, `{"key":"user-1","bytes_per_second":0}`)
	}))
	defer rate.Close()
	s := &scheduler{slots: map[string]slot{}}
	h := handler(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { io.Copy(io.Discard, r.Body); w.WriteHeader(204) }), rate.Client(), rate.URL, "secret", s, t.TempDir())
	w := httptest.NewRecorder()
	h.ServeHTTP(w, httptest.NewRequest("PATCH", "/files/abc123", strings.NewReader("five!")))
	if w.Code != 204 || s.metrics.bytes.Load() != 5 || s.metrics.requests.Load() != 1 || s.metrics.active.Load() != 0 {
		t.Fatal("incorrect proxy metrics")
	}
}
