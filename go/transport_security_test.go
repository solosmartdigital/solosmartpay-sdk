package solosmartpay

import (
	"context"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestPlainHTTPIsRefusedExceptForLocalhost(t *testing.T) {
	for _, bad := range []string{"http://pay.example.com/v1", "ftp://pay.example.com/v1", "pay.example.com/v1", "https:///v1"} {
		if _, err := New("ssp_"+"a"+"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa", bad); err == nil {
			t.Errorf("%q should be refused", bad)
		}
	}
	for _, good := range []string{"https://pay.example.com/v1", "http://localhost:8000/v1", "http://127.0.0.1:8000/v1"} {
		if _, err := New("ssp_"+"a"+"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa", good); err != nil {
			t.Errorf("%q should be accepted: %v", good, err)
		}
	}
}

func TestARedirectIsNotFollowed(t *testing.T) {
	hits := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		hits++
		if r.URL.Path == "/v1/payment-methods" {
			http.Redirect(w, r, "/elsewhere", http.StatusFound)
		}
	}))
	defer srv.Close()
	c, err := New("ssp_"+"a"+"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa", srv.URL+"/v1")
	if err != nil {
		t.Fatal(err)
	}
	c.maxRetries = 0
	if _, err := c.PaymentMethods(context.Background()); err == nil {
		t.Error("a redirect must surface as an error")
	}
	if hits != 1 {
		t.Errorf("expected 1 request, got %d", hits)
	}
}
