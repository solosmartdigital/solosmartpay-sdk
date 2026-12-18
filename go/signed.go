package solosmartpay

import (
	"bytes"
	"context"
	"crypto"
	"crypto/rand"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"errors"
	"io"
	"net/http"
	"strconv"
	"sync"
	"time"
)

// signedCredential is the Client ID + Client Secret + RSA key of Dashboard > Integrasi API, with its cached token.
type signedCredential struct {
	id, secret string
	key        *rsa.PrivateKey

	mu      sync.Mutex
	token   string
	sandbox bool
	until   time.Time
}

// NewSigned creates a client for a signed credential. privateKeyPEM is the RSA private key whose public key you
// uploaded. The SDK exchanges the credential for a 15 minute access token and signs every request.
func NewSigned(clientID, clientSecret string, privateKeyPEM []byte, baseURL string, opts ...Option) (*Client, error) {
	if clientID == "" || clientSecret == "" {
		return nil, errors.New("solosmartpay: clientID dan clientSecret wajib diisi")
	}
	block, _ := pem.Decode(privateKeyPEM)
	if block == nil {
		return nil, errors.New("solosmartpay: private key bukan PEM")
	}
	var key *rsa.PrivateKey
	if parsed, err := x509.ParsePKCS8PrivateKey(block.Bytes); err == nil {
		key, _ = parsed.(*rsa.PrivateKey)
	} else {
		key, _ = x509.ParsePKCS1PrivateKey(block.Bytes)
	}
	if key == nil {
		return nil, errors.New("solosmartpay: private key bukan RSA")
	}
	c, err := newClient(baseURL, opts)
	if err != nil {
		return nil, err
	}
	c.cred = &signedCredential{id: clientID, secret: clientSecret, key: key}
	return c, nil
}

func sha(b []byte) string {
	sum := sha256.Sum256(b)
	return hex.EncodeToString(sum[:])
}

// sign covers the exact method, path, body and access token that are sent. A nonce is accepted once.
func (s *signedCredential) sign(req *http.Request, payload []byte, access string) error {
	raw := make([]byte, 16)
	if _, err := rand.Read(raw); err != nil {
		return err
	}
	timestamp, nonce := strconv.FormatInt(time.Now().Unix(), 10), hex.EncodeToString(raw)
	canonical := s.id + "\n" + req.Method + "\n" + req.URL.RequestURI() + "\n" + sha(payload) + "\n" + timestamp + "\n" + nonce + "\n" + sha([]byte(access))
	digest := sha256.Sum256([]byte(canonical))
	signature, err := rsa.SignPKCS1v15(rand.Reader, s.key, crypto.SHA256, digest[:])
	if err != nil {
		return err
	}
	req.Header.Set("X-Client-ID", s.id)
	req.Header.Set("X-Timestamp", timestamp)
	req.Header.Set("X-Nonce", nonce)
	req.Header.Set("X-Signature", base64.StdEncoding.EncodeToString(signature))
	return nil
}

// accessToken returns the cached token, renewing it 30 seconds before it ends.
func (c *Client) accessToken(ctx context.Context) (string, error) {
	s := c.cred
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.token != "" && time.Now().Before(s.until) {
		return s.token, nil
	}
	payload, err := json.Marshal(map[string]string{"grant_type": "client_credentials", "client_id": s.id, "client_secret": s.secret})
	if err != nil {
		return "", err
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.baseURL+"/access-token", bytes.NewReader(payload))
	if err != nil {
		return "", err
	}
	req.Header.Set("Accept", "application/json")
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("User-Agent", "solosmartpay-go/"+Version)
	if c.merchantID != "" {
		req.Header.Set("X-Merchant-ID", c.merchantID)
	}
	if err := s.sign(req, payload, ""); err != nil {
		return "", err
	}
	res, err := c.httpClient.Do(req)
	if err != nil {
		return "", &Error{Message: "tidak bisa terhubung ke Solosmartpay: " + err.Error()}
	}
	defer res.Body.Close()
	raw, _ := io.ReadAll(io.LimitReader(res.Body, 1<<20))
	var out struct {
		AccessToken string `json:"access_token"`
		ExpiresIn   int    `json:"expires_in"`
		Sandbox     bool   `json:"sandbox"`
	}
	_ = json.Unmarshal(raw, &out)
	if res.StatusCode < 200 || res.StatusCode >= 300 || out.AccessToken == "" {
		apiErr := &Error{Status: res.StatusCode}
		_ = json.Unmarshal(raw, apiErr)
		if apiErr.Message == "" {
			apiErr.Message = http.StatusText(res.StatusCode)
		}
		return "", apiErr
	}
	s.token, s.sandbox, s.until = out.AccessToken, out.Sandbox, time.Now().Add(time.Duration(out.ExpiresIn-30)*time.Second)
	return s.token, nil
}

// forget drops a token the server no longer accepts.
func (s *signedCredential) forget() {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.token = ""
}
