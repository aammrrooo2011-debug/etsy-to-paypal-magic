import { useEffect, useRef, useState } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { CheckCircle, Package, MapPin, Mail, ArrowLeft, Loader2, Sparkles } from "lucide-react";
import Footer from "@/components/Footer";
import { Button } from "@/components/ui/button";

interface OrderDetails {
  id: string;
  payment_status: string;
  status: string;
  customer_name: string;
  customer_email: string | null;
  customer_phone: string | null;
  amount_total: number;
  currency: string;
  variation: string;
  personalization: string;
  shipping_address: {
    line1: string | null;
    line2: string | null;
    city: string | null;
    postal_code: string | null;
    country: string | null;
  } | null;
}

const Success = () => {
  const [searchParams] = useSearchParams();
  const sessionId = searchParams.get("session_id");
  const [order, setOrder] = useState<OrderDetails | null>(null);
  const [loading, setLoading] = useState<boolean>(Boolean(sessionId));
  const [error, setError] = useState<string | null>(null);
  const trackedRef = useRef(false);

  useEffect(() => {
    if (!sessionId) {
      setLoading(false);
      return;
    }

    let cancelled = false;

    const loadOrder = async () => {
      try {
        const res = await fetch(
          `/api/get-stripe-session.php?session_id=${encodeURIComponent(sessionId)}`
        );
        const data = await res.json();
        if (!res.ok) {
          throw new Error(data?.error || "Could not load order details.");
        }
        if (cancelled) return;

        setOrder(data);

        // Fire Meta Pixel Purchase once per session_id (deduplicated with Meta CAPI via eventID)
        const storageKey = `fbq_purchase_${sessionId}`;
        if (!trackedRef.current && !sessionStorage.getItem(storageKey)) {
          trackedRef.current = true;
          if (typeof window.fbq !== "undefined" && data.payment_status === "paid") {
            window.fbq(
              "track",
              "Purchase",
              {
                value: data.amount_total,
                currency: data.currency,
                content_name: data.variation,
                content_category: "Quran Set",
              },
              { eventID: sessionId }
            );
            sessionStorage.setItem(storageKey, "1");
          }
        }
      } catch (err: any) {
        if (!cancelled) {
          setError(err?.message || "Unable to load order details.");
        }
      } finally {
        if (!cancelled) {
          setLoading(false);
        }
      }
    };

    loadOrder();
    return () => {
      cancelled = true;
    };
  }, [sessionId]);

  const formatAddress = (addr: OrderDetails["shipping_address"]) => {
    if (!addr) return null;
    const parts = [addr.line1, addr.line2, addr.city, addr.postal_code, addr.country].filter(Boolean);
    return parts.length > 0 ? parts.join(", ") : null;
  };

  return (
    <div className="min-h-screen bg-cream/30 flex flex-col justify-between">
      <main className="container px-4 md:px-6 py-16 md:py-24">
        <div className="max-w-2xl mx-auto">
          <div className="bg-white p-8 md:p-10 rounded-3xl shadow-sm border-2 border-emerald-500/20 text-center">
            <div className="w-16 h-16 rounded-full bg-emerald-100 text-emerald-700 flex items-center justify-center mx-auto mb-6">
              <CheckCircle className="w-9 h-9" />
            </div>

            <h1 className="text-3xl md:text-4xl font-bold text-foreground mb-3">
              Order Confirmed!
            </h1>
            <p className="text-muted-foreground mb-8">
              Jazakallah khair for your order. Thank you for shopping with Serace Islamic Gifts.
            </p>

            {loading && (
              <div className="flex items-center justify-center gap-2 py-8 text-muted-foreground">
                <Loader2 className="w-5 h-5 animate-spin" />
                <span>Loading your order details...</span>
              </div>
            )}

            {error && !loading && (
              <div className="bg-amber-50 border border-amber-200 rounded-2xl p-4 text-sm text-amber-800 mb-6">
                Your payment succeeded, though we could not display the summary right now ({error}).
              </div>
            )}

            {order && !loading && (
              <div className="text-left bg-cream/40 border border-gold/20 rounded-2xl p-6 space-y-4 mb-8">
                <div className="flex items-center justify-between border-b border-gold/15 pb-3">
                  <span className="text-xs uppercase tracking-wider text-muted-foreground font-semibold">
                    Order Reference
                  </span>
                  <span className="text-xs font-mono text-foreground break-all max-w-[65%] text-right">
                    {order.id}
                  </span>
                </div>

                <div className="flex items-start gap-3">
                  <Package className="w-5 h-5 text-emerald-700 mt-0.5 flex-shrink-0" />
                  <div className="flex-1">
                    <p className="font-semibold text-foreground">{order.variation}</p>
                    {order.personalization && order.personalization !== "None" && (
                      <p className="text-sm text-muted-foreground flex items-center gap-1.5 mt-1">
                        <Sparkles className="w-3.5 h-3.5 text-amber-600" />
                        Personalization: <strong className="text-foreground">{order.personalization}</strong>
                      </p>
                    )}
                  </div>
                  <div className="font-bold text-lg text-foreground">
                    {order.currency} {order.amount_total.toFixed(2)}
                  </div>
                </div>

                <div className="border-t border-gold/15 pt-4 space-y-2.5 text-sm">
                  <div className="flex items-center gap-2.5 text-muted-foreground">
                    <Mail className="w-4 h-4 text-emerald-700 flex-shrink-0" />
                    <span>
                      {order.customer_name}
                      {order.customer_email ? ` (${order.customer_email})` : ""}
                    </span>
                  </div>

                  {formatAddress(order.shipping_address) && (
                    <div className="flex items-start gap-2.5 text-muted-foreground">
                      <MapPin className="w-4 h-4 text-emerald-700 mt-0.5 flex-shrink-0" />
                      <span>{formatAddress(order.shipping_address)}</span>
                    </div>
                  )}
                </div>
              </div>
            )}

            <div className="flex flex-col sm:flex-row gap-3 justify-center">
              <Button asChild size="lg" className="bg-emerald-700 hover:bg-emerald-800 text-white">
                <Link to="/shop">
                  <ArrowLeft className="w-4 h-4 mr-2" />
                  Continue Shopping
                </Link>
              </Button>
              <Button asChild variant="outline" size="lg">
                <Link to="/">Back to Home</Link>
              </Button>
            </div>
          </div>
        </div>
      </main>
      <Footer />
    </div>
  );
};

export default Success;
