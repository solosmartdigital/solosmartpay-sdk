# Solosmartpay Go SDK

Go ≥ 1.21, standard library only. Server-side use only.

```bash
go get github.com/solosmartdigital/solosmartpay-sdk/go
```

```go
import solosmartpay "github.com/solosmartdigital/solosmartpay-sdk/go"
```

The module lives in the `go/` folder of the SDK repo, so versions are tagged `go/v1.2.0`, `go/v1.2.1`, and so on.

## Credentials

Client ID is your account ID (shown under the dashboard logo and in Integrasi API), the same for all your stores. Client Secret and the key pair belong to one credential, which belongs to one store (its Merchant ID is shown next to the Client ID).

Upload your RSA public key in Dashboard > Integrasi API, allow your server's outgoing IP, then:

```go
key, _ := os.ReadFile(os.Getenv("SSP_PRIVATE_KEY_PATH"))
ssp, err := solosmartpay.NewSigned(os.Getenv("SSP_CLIENT_ID"), os.Getenv("SSP_CLIENT_SECRET"), key, "https://YOUR-SOLOSMARTPAY-DOMAIN/v1")
```

`New(token, baseURL)` still works for stores that hold a static `ssp_` token.

## Create, wait, show

```go
ssp, err := solosmartpay.New(os.Getenv("SOLOSMARTPAY_TOKEN"), "https://YOUR-SOLOSMARTPAY-DOMAIN/v1")
if err != nil { log.Fatal(err) }

qris, err := ssp.Qris.Create(ctx, solosmartpay.QrisParams{Amount: 50000, Reference: "ORDER-123", IdempotencyKey: "order-123-create"})
var apiErr *solosmartpay.Error
if errors.As(err, &apiErr) { log.Println(apiErr.Status, apiErr.Message) }

qris, err = ssp.Qris.WaitUntilReady(ctx, qris.ID, nil) // polls until the checkout is available

fmt.Println(qris.TotalAmount) // the exact amount to pay (no unique code)
fmt.Println(*qris.EmbedURL)   // give this to the browser: openCheckout(embedUrl)
fmt.Println(*qris.QrisImage)  // PNG data URI for a custom UI
```

Same flow for virtual account, e-wallet, and retail:

```go
method, _ := ssp.Methods.Find(ctx, "BR")      // *PaymentMethod or nil
ok := method.Accepts(150000)                  // inside the method's limits?

bill, _ := ssp.Payments.Create(ctx, solosmartpay.PaymentParams{Amount: 150000, Method: "BR", Reference: "ORDER-124", IdempotencyKey: "order-124-create"}) // or "all"
bill, _ = ssp.Payments.WaitUntilReady(ctx, bill.ID, &solosmartpay.WaitOptions{Timeout: time.Minute})

ewallets, _ := ssp.Methods.All(ctx, solosmartpay.GroupEwallet)
_, _ = ssp.Qris.Cancel(ctx, qris.ID)          // while still pending
```

`Invoice` (also named `Qris` and `Payment`) has `IsPending()`, `IsPaid()`, `IsExpired()`, `IsCancelled()`, `IsReady()`, and `StatusURL`. Pointer fields are `nil` when the API returns `null`; dates are `*time.Time`.

## Webhook

```go
http.HandleFunc("/webhook/solosmartpay", func(w http.ResponseWriter, r *http.Request) {
    raw, _ := io.ReadAll(r.Body)
    ev, err := solosmartpay.VerifyWebhook(raw, r.Header.Get("X-SoloSmartPay-Signature"), r.Header.Get("X-SoloSmartPay-Timestamp"), os.Getenv("SOLOSMARTPAY_WEBHOOK_SECRET"), 0)
    if err != nil { w.WriteHeader(http.StatusUnauthorized); return }
    if ev.IsPaid() {
        // match *ev.Data.Reference and ev.Data.Amount to your order; dedupe on ev.ID
    }
    w.WriteHeader(http.StatusOK)
})
```

## Sandbox

A token starting with `ssp_test_` is a **sandbox token**: it creates test payments only (no money, no KYC, nothing reaches your balance or reports). Same endpoints, limits and response shape as production.

```go
ssp, _ := solosmartpay.New(os.Getenv("SOLOSMARTPAY_SANDBOX_TOKEN"), "https://your-domain/v1")
ssp.IsSandbox() // true

qris, _ := ssp.Qris.Create(ctx, solosmartpay.QrisParams{Amount: 50000, IdempotencyKey: "order-1-create"})
qris.IsSandbox() // true

ssp.Sandbox.Pay(ctx, qris.ID)    // payment.paid goes to your webhook, flagged sandbox
ssp.Sandbox.Fail(ctx, qris.ID)   // invoice.failed
ssp.Sandbox.Expire(ctx, qris.ID) // invoice.expired
```

`ssp.Sandbox` returns an error with a live token. Webhooks carry `sandbox: true`: check `event.IsSandbox()` and never mark a real order paid from one.

## Notes

- Creation returns `202`; use `WaitUntilReady` (or poll `StatusURL`) before showing the checkout. Reuse an idempotency key only with the same request body.
- The flat helpers (`CreateQris`, `GetQris`, `CancelQris`, `CreatePayment`, `GetPayment`, `CancelPayment`, `PaymentMethods`) remain. `ProvisionQris` and its `quote_id` are removed: the API no longer has a quote step. `Invoice` dates are now `*time.Time` and `WebhookEvent.Data` is an `Invoice`.
- Run tests with `go test ./...`.
