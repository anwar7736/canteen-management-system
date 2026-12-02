'use client';

import { useEffect, useState } from 'react';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { faLayerGroup } from '@fortawesome/free-solid-svg-icons';

type Plan = {
  id: number;
  name: string;
  slug: string;
  price: number;
  currency: string;
  interval: string;
  trial_days: number;
  active: boolean;
};

export default function PlatformPlans() {
  const [plans, setPlans] = useState<Plan[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  useEffect(() => {
    let active = true;
    fetch('/api/backend/platform/plans', { cache: 'no-store' })
      .then(async (response) => {
        if (!response.ok) throw new Error('Could not load subscription plans.');
        return response.json() as Promise<Plan[]>;
      })
      .then((result) => {
        if (!active) return;
        if (!Array.isArray(result)) throw new Error('The subscription plans response was invalid.');
        setPlans(result);
      })
      .catch((reason: unknown) => {
        if (active) setError(reason instanceof Error ? reason.message : 'Could not load subscription plans.');
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, []);

  return (
    <section className="platform-page">
      <div className="platform-panel">
        <div className="mb-5">
          <p className="mb-1 text-xs font-bold uppercase tracking-[.14em] text-emerald-700">Billing setup</p>
          <h1 className="m-0 text-2xl font-extrabold">Subscription plans</h1>
        </div>
        {error && <p className="mb-5 rounded-xl bg-red-950 px-4 py-3 text-red-200" role="alert">{error}</p>}
        {loading ? (
          <p className="py-6 text-slate-500" role="status">Loading subscription plans…</p>
        ) : plans.length === 0 ? (
          <p className="py-6 text-slate-500">No subscription plans are available.</p>
        ) : (
          <div className="grid gap-3 md:grid-cols-3">
            {plans.map((plan) => (
              <article
                key={plan.id}
                className="platform-plan-card rounded-2xl p-5 shadow-sm transition hover:-translate-y-1 hover:shadow-lg"
              >
                <span className="mb-4 grid h-10 w-10 place-items-center rounded-xl bg-emerald-50 text-emerald-700">
                  <FontAwesomeIcon icon={faLayerGroup} aria-hidden="true" />
                </span>
                <h2 className="m-0 text-lg font-extrabold">{plan.name}</h2>
                <p className="mb-0 mt-3 text-2xl font-extrabold">
                  {plan.currency} {Number(plan.price).toLocaleString()}
                </p>
                <p className="mt-1 text-sm text-slate-400">
                  {plan.interval} · {plan.trial_days} trial days
                </p>
                <span className={`platform-chip ${plan.active ? '' : 'is-warning'}`}>
                  {plan.active ? 'Available' : 'Inactive'}
                </span>
              </article>
            ))}
          </div>
        )}
      </div>
    </section>
  );
}
