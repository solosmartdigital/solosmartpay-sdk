package solosmartpay

import (
	"context"
	"crypto/rand"
	"crypto/rsa"
	"crypto/x509"
	"encoding/pem"
	"fmt"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestMerchantIDGoesWithTheTokenCallOnlyAndOnlyWhenGiven(t *testing.T) {
	key, _ := rsa.GenerateKey(rand.Reader, 2048)
	der, _ := x509.MarshalPKCS8PrivateKey(key)
	pemKey := pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: der})
	var tokenCall, apiCall string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/v1/access-token" {
			tokenCall = r.Header.Get("X-Merchant-ID")
			fmt.Fprint(w, `{"access_token":"ssp_access_x","expires_in":900}`)
			return
		}
		apiCall = r.Header.Get("X-Merchant-ID")
		fmt.Fprint(w, `{"data":{"id":"x"}}`)
	}))
	defer srv.Close()

	c, err := NewSigned("cid_1", "sec", pemKey, srv.URL+"/v1/", WithMerchantID("4"))
	if err != nil {
		t.Fatal(err)
	}
	if _, err := c.GetQris(context.Background(), "x"); err != nil {
		t.Fatal(err)
	}
	if tokenCall != "4" || apiCall != "" {
		t.Fatalf("token call %q, api call %q", tokenCall, apiCall)
	}
	tokenCall = "?"
	c, _ = NewSigned("cid_1", "sec", pemKey, srv.URL+"/v1/")
	if _, err := c.GetQris(context.Background(), "x"); err != nil || tokenCall != "" {
		t.Fatalf("without an id the header must be absent: err=%v header=%q", err, tokenCall)
	}
}
