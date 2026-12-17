package solosmartpay

import (
	"context"
	"crypto"
	"crypto/rand"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/pem"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestSignedRequestsAreSignedOverWhatIsSent(t *testing.T) {
	key, _ := rsa.GenerateKey(rand.Reader, 2048)
	der, _ := x509.MarshalPKCS8PrivateKey(key)
	pemKey := pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: der})
	tokens, reject := 0, false
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		access := strings.TrimPrefix(r.Header.Get("Authorization"), "Bearer ")
		canonical := strings.Join([]string{"cid_1", r.Method, r.URL.RequestURI(), sha(body), r.Header.Get("X-Timestamp"), r.Header.Get("X-Nonce"), sha([]byte(access))}, "\n")
		digest := sha256.Sum256([]byte(canonical))
		signature, _ := base64.StdEncoding.DecodeString(r.Header.Get("X-Signature"))
		if err := rsa.VerifyPKCS1v15(&key.PublicKey, crypto.SHA256, digest[:], signature); err != nil || r.Header.Get("X-API-Token") != "" {
			t.Errorf("bad signature on %s %s", r.Method, r.URL)
		}
		if r.URL.Path == "/v1/access-token" {
			tokens++
			fmt.Fprintf(w, `{"access_token":"ssp_access_%d","expires_in":900,"sandbox":true}`, tokens)
			return
		}
		if reject {
			reject = false
			w.WriteHeader(401)
			return
		}
		fmt.Fprint(w, `{"data":{"id":"x"}}`)
	}))
	defer srv.Close()

	c, err := NewSigned("cid_1", "sec", pemKey, srv.URL+"/v1/")
	if err != nil {
		t.Fatal(err)
	}
	ctx := context.Background()
	if _, err := c.CreateQris(ctx, 5000, "", "order-0001"); err != nil {
		t.Fatal(err)
	}
	if _, err := c.GetQris(ctx, "x?a"); err != nil {
		t.Fatal(err)
	}
	if tokens != 1 || !c.IsSandbox() {
		t.Fatalf("tokens=%d sandbox=%v", tokens, c.IsSandbox())
	}
	reject = true
	if _, err := c.GetQris(ctx, "x"); err != nil || tokens != 2 {
		t.Fatalf("renewal: err=%v tokens=%d", err, tokens)
	}
}
