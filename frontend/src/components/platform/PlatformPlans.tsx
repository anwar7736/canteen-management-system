'use client';

import { useEffect, useState, type FormEvent } from 'react';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import {
  faLayerGroup,
  faPause,
  faPenToSquare,
  faPlay,
  faPlus,
  faTrashCan,
  faXmark,
} from '@fortawesome/free-solid-svg-icons';
import confirmAction from '../../utils/confirmAction';

type Plan = {
  id: number;
  name: string;
  slug: string;
  price: string | number;
  currency: string;
  interval: 'monthly' | 'yearly';
  trial_days: number;
  max_members: number | null;
  features: string[] | null;
  active: boolean;
};

type PlanDraft = {
  name: string;
  slug: string;
  price: string;
  interval: 'monthly' | 'yearly';
  trial_days: string;
  max_members: string;
  features: string;
  active: boolean;
};

const EMPTY_DRAFT: PlanDraft = {
  name: '',
  slug: '',
  price: '',
  interval: 'monthly',
  trial_days: '0',
  max_members: '',
  features: '',
  active: true,
};

function isPlan(value: unknown): value is Plan {
  if (!value || typeof value !== 'object') return false;
  const plan = value as Record<string, unknown>;
  return typeof plan.id === 'number'
    && typeof plan.name === 'string'
    && typeof plan.slug === 'string'
    && (typeof plan.price === 'number' || typeof plan.price === 'string')
    && typeof plan.currency === 'string'
    && (plan.interval === 'monthly' || plan.interval === 'yearly')
    && typeof plan.trial_days === 'number'
    && (typeof plan.max_members === 'number' || plan.max_members === null)
    && (Array.isArray(plan.features) || plan.features === null)
    && typeof plan.active === 'boolean';
}

function getResponseError(payload: unknown, fallback: string): string {
  if (!payload || typeof payload !== 'object') return fallback;
  const data = payload as Record<string, unknown>;
  if (typeof data.message === 'string') return data.message;
  if (data.errors && typeof data.errors === 'object') {
    for (const value of Object.values(data.errors)) {
      if (Array.isArray(value) && typeof value[0] === 'string') return value[0];
    }
  }
  return fallback;
}

async function readResponse(response: Response, fallback: string): Promise<unknown> {
  let payload: unknown;
  try {
    payload = await response.json();
  } catch {
    throw new Error(response.ok ? 'The subscription plan response was invalid.' : `${fallback} (${response.status}).`);
  }
  if (!response.ok) throw new Error(getResponseError(payload, fallback));
  return payload;
}

function toDraft(plan: Plan): PlanDraft {
  return {
    name: plan.name,
    slug: plan.slug,
    price: String(plan.price),
    interval: plan.interval,
    trial_days: String(plan.trial_days),
    max_members: plan.max_members === null ? '' : String(plan.max_members),
    features: (plan.features || []).join(', '),
    active: plan.active,
  };
}

function sortPlans(plans: Plan[]): Plan[] {
  return [...plans].sort((first, second) => Number(first.price) - Number(second.price));
}

export default function PlatformPlans() {
  const [plans, setPlans] = useState<Plan[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [editorOpen, setEditorOpen] = useState(false);
  const [editingPlanId, setEditingPlanId] = useState<number | null>(null);
  const [draft, setDraft] = useState<PlanDraft>(EMPTY_DRAFT);
  const [saving, setSaving] = useState(false);
  const [pendingPlanId, setPendingPlanId] = useState<number | null>(null);

  useEffect(() => {
    let active = true;
    fetch('/api/backend/platform/plans', { cache: 'no-store' })
      .then((response) => readResponse(response, 'Could not load subscription plans.'))
      .then((result) => {
        if (!active) return;
        if (!Array.isArray(result) || !result.every(isPlan)) {
          throw new Error('The subscription plans response was invalid.');
        }
        setPlans(sortPlans(result));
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

  function openCreateForm() {
    setDraft(EMPTY_DRAFT);
    setEditingPlanId(null);
    setEditorOpen(true);
    setError('');
  }

  function openEditForm(plan: Plan) {
    setDraft(toDraft(plan));
    setEditingPlanId(plan.id);
    setEditorOpen(true);
    setError('');
  }

  function closeForm() {
    setEditorOpen(false);
    setEditingPlanId(null);
    setDraft(EMPTY_DRAFT);
  }

  async function savePlan(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setSaving(true);
    setError('');
    const payload = {
      name: draft.name.trim(),
      slug: draft.slug.trim(),
      price: Number(draft.price),
      currency: 'BDT',
      interval: draft.interval,
      trial_days: Number(draft.trial_days),
      max_members: draft.max_members.trim() ? Number(draft.max_members) : null,
      features: draft.features.split(',').map((feature) => feature.trim()).filter(Boolean),
      active: draft.active,
    };
    try {
      const response = await fetch(
        editingPlanId === null
          ? '/api/backend/platform/plans'
          : `/api/backend/platform/plans/${editingPlanId}`,
        {
          method: editingPlanId === null ? 'POST' : 'PUT',
          headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
          body: JSON.stringify(payload),
        }
      );
      const result = await readResponse(response, 'Could not save subscription plan.');
      if (!isPlan(result)) throw new Error('The saved plan response was invalid.');
      setPlans((current) => sortPlans(editingPlanId === null
        ? [...current, result]
        : current.map((plan) => plan.id === result.id ? result : plan)));
      closeForm();
    } catch (reason: unknown) {
      setError(reason instanceof Error ? reason.message : 'Could not save subscription plan.');
    } finally {
      setSaving(false);
    }
  }

  async function changePlanStatus(plan: Plan) {
    const active = !plan.active;
    const confirmed = await confirmAction({
      title: `${active ? 'Activate' : 'Deactivate'} ${plan.name}?`,
      text: active
        ? 'This plan will be available for new subscriptions.'
        : 'This plan will no longer be available for new subscriptions.',
      confirmButtonText: active ? 'Activate plan' : 'Deactivate plan',
    });
    if (!confirmed) return;

    setPendingPlanId(plan.id);
    setError('');
    try {
      const response = await fetch(`/api/backend/platform/plans/${plan.id}`, {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({
          name: plan.name,
          slug: plan.slug,
          price: Number(plan.price),
          currency: plan.currency,
          interval: plan.interval,
          trial_days: plan.trial_days,
          max_members: plan.max_members,
          features: plan.features || [],
          active,
        }),
      });
      const result = await readResponse(response, 'Could not update plan status.');
      if (!isPlan(result)) throw new Error('The updated plan response was invalid.');
      setPlans((current) => sortPlans(current.map((item) => item.id === result.id ? result : item)));
    } catch (reason: unknown) {
      setError(reason instanceof Error ? reason.message : 'Could not update plan status.');
    } finally {
      setPendingPlanId(null);
    }
  }

  async function deletePlan(plan: Plan) {
    const confirmed = await confirmAction({
      title: `Delete ${plan.name}?`,
      text: 'Plans linked to tenant subscriptions or payment history cannot be deleted. Deactivate those plans instead.',
      confirmButtonText: 'Delete plan',
    });
    if (!confirmed) return;

    setPendingPlanId(plan.id);
    setError('');
    try {
      const response = await fetch(`/api/backend/platform/plans/${plan.id}`, {
        method: 'DELETE',
        headers: { Accept: 'application/json' },
      });
      await readResponse(response, 'Could not delete subscription plan.');
      setPlans((current) => current.filter((item) => item.id !== plan.id));
      if (editingPlanId === plan.id) closeForm();
    } catch (reason: unknown) {
      setError(reason instanceof Error ? reason.message : 'Could not delete subscription plan.');
    } finally {
      setPendingPlanId(null);
    }
  }

  return (
    <section className="platform-page">
      <div className="platform-panel">
        <div className="mb-5 flex flex-wrap items-end justify-between gap-3">
          <div>
            <p className="mb-1 text-xs font-bold uppercase tracking-[.14em] text-emerald-700">Billing setup</p>
            <h1 className="m-0 text-2xl font-extrabold">Subscription plans</h1>
          </div>
          <button
            type="button"
            className="platform-hero-action inline-flex items-center justify-center gap-2 rounded-xl bg-emerald-700 px-4 py-3 font-bold text-white"
            onClick={openCreateForm}
          >
            <FontAwesomeIcon icon={faPlus} aria-hidden="true" />
            Add plan
          </button>
        </div>

        {error && <p className="mb-5 rounded-xl bg-red-950 px-4 py-3 text-red-200" role="alert">{error}</p>}

        {editorOpen && (
          <form className="mb-6 rounded-2xl border border-slate-200 p-5" onSubmit={savePlan}>
            <div className="mb-4 flex items-center justify-between gap-3">
              <h2 className="m-0 text-lg font-extrabold">{editingPlanId === null ? 'Create plan' : 'Edit plan'}</h2>
              <button
                type="button"
                className="table-action-button table-action-warning"
                onClick={closeForm}
                aria-label="Close plan editor"
              >
                <FontAwesomeIcon icon={faXmark} aria-hidden="true" />
              </button>
            </div>
            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
              <label className="block text-sm font-bold text-slate-600">
                Plan name
                <input
                  className="platform-filter mt-1 w-full"
                  value={draft.name}
                  onChange={(event) => setDraft((current) => ({ ...current, name: event.target.value }))}
                  maxLength={100}
                  required
                />
              </label>
              <label className="block text-sm font-bold text-slate-600">
                Slug
                <input
                  className="platform-filter mt-1 w-full"
                  value={draft.slug}
                  onChange={(event) => setDraft((current) => ({ ...current, slug: event.target.value.toLowerCase() }))}
                  maxLength={80}
                  pattern="[a-z0-9]+(?:-[a-z0-9]+)*"
                  required
                />
              </label>
              <label className="block text-sm font-bold text-slate-600">
                Price (BDT)
                <input
                  className="platform-filter mt-1 w-full"
                  type="number"
                  min="0"
                  max="99999999.99"
                  step="0.01"
                  value={draft.price}
                  onChange={(event) => setDraft((current) => ({ ...current, price: event.target.value }))}
                  required
                />
              </label>
              <label className="block text-sm font-bold text-slate-600">
                Billing interval
                <select
                  className="platform-filter mt-1 w-full"
                  value={draft.interval}
                  onChange={(event) => setDraft((current) => ({
                    ...current,
                    interval: event.target.value as PlanDraft['interval'],
                  }))}
                >
                  <option value="monthly">Monthly</option>
                  <option value="yearly">Yearly</option>
                </select>
              </label>
              <label className="block text-sm font-bold text-slate-600">
                Trial days
                <input
                  className="platform-filter mt-1 w-full"
                  type="number"
                  min="0"
                  max="90"
                  step="1"
                  value={draft.trial_days}
                  onChange={(event) => setDraft((current) => ({ ...current, trial_days: event.target.value }))}
                  required
                />
              </label>
              <label className="block text-sm font-bold text-slate-600">
                Maximum members
                <input
                  className="platform-filter mt-1 w-full"
                  type="number"
                  min="1"
                  max="1000000"
                  step="1"
                  value={draft.max_members}
                  onChange={(event) => setDraft((current) => ({ ...current, max_members: event.target.value }))}
                  placeholder="Unlimited"
                />
              </label>
              <label className="block text-sm font-bold text-slate-600 sm:col-span-2 lg:col-span-3">
                Features (comma-separated)
                <textarea
                  className="platform-filter mt-1 w-full"
                  style={{ minHeight: 88 }}
                  value={draft.features}
                  onChange={(event) => setDraft((current) => ({ ...current, features: event.target.value }))}
                  placeholder="member_management, meal_orders, reports"
                />
              </label>
            </div>
            <label className="mt-4 inline-flex items-center gap-2 text-sm font-bold text-slate-600">
              <input
                type="checkbox"
                checked={draft.active}
                onChange={(event) => setDraft((current) => ({ ...current, active: event.target.checked }))}
              />
              Active and available for new subscriptions
            </label>
            <div className="mt-5 flex flex-wrap justify-end gap-2">
              <button type="button" className="platform-filter font-bold" onClick={closeForm} disabled={saving}>
                Cancel
              </button>
              <button
                type="submit"
                className="platform-hero-action rounded-xl bg-emerald-700 px-4 py-3 font-bold text-white disabled:opacity-50"
                disabled={saving}
              >
                {saving ? 'Saving…' : editingPlanId === null ? 'Create plan' : 'Save changes'}
              </button>
            </div>
          </form>
        )}

        {loading ? (
          <p className="py-6 text-slate-500" role="status">Loading subscription plans…</p>
        ) : plans.length === 0 ? (
          <p className="py-6 text-slate-500">No subscription plans are available.</p>
        ) : (
          <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            {plans.map((plan) => (
              <article
                key={plan.id}
                className="platform-plan-card rounded-2xl p-5 shadow-sm transition hover:-translate-y-1 hover:shadow-lg"
              >
                <div className="mb-4 flex items-start justify-between gap-3">
                  <span className="grid h-10 w-10 place-items-center rounded-xl bg-emerald-50 text-emerald-700">
                    <FontAwesomeIcon icon={faLayerGroup} aria-hidden="true" />
                  </span>
                  <div className="table-action-group">
                    <button
                      type="button"
                      className="table-action-button table-action-success"
                      onClick={() => openEditForm(plan)}
                      disabled={saving || pendingPlanId !== null}
                      title={`Edit ${plan.name}`}
                      aria-label={`Edit ${plan.name}`}
                    >
                      <FontAwesomeIcon icon={faPenToSquare} aria-hidden="true" />
                    </button>
                    <button
                      type="button"
                      className={`table-action-button ${plan.active ? 'table-action-warning' : 'table-action-success'}`}
                      onClick={() => void changePlanStatus(plan)}
                      disabled={saving || pendingPlanId !== null}
                      title={plan.active ? `Deactivate ${plan.name}` : `Activate ${plan.name}`}
                      aria-label={plan.active ? `Deactivate ${plan.name}` : `Activate ${plan.name}`}
                    >
                      <FontAwesomeIcon icon={plan.active ? faPause : faPlay} aria-hidden="true" />
                    </button>
                    <button
                      type="button"
                      className="table-action-button table-action-danger"
                      onClick={() => void deletePlan(plan)}
                      disabled={saving || pendingPlanId !== null}
                      title={`Delete ${plan.name}`}
                      aria-label={`Delete ${plan.name}`}
                    >
                      <FontAwesomeIcon icon={faTrashCan} aria-hidden="true" />
                    </button>
                  </div>
                </div>
                <h2 className="m-0 text-lg font-extrabold">{plan.name}</h2>
                <p className="mt-1 text-xs text-slate-500">{plan.slug}</p>
                <p className="mb-0 mt-3 text-2xl font-extrabold">
                  {plan.currency} {Number(plan.price).toLocaleString()}
                </p>
                <p className="mt-1 text-sm text-slate-400">
                  {plan.interval} · {plan.trial_days} trial days
                </p>
                <p className="mt-1 text-sm text-slate-400">
                  {plan.max_members === null ? 'Unlimited members' : `Up to ${plan.max_members} members`}
                </p>
                <p className="mt-2 text-xs text-slate-500">
                  {(plan.features || []).length ? (plan.features || []).join(', ') : 'No features listed'}
                </p>
                <span className={`mt-4 platform-chip ${plan.active ? '' : 'is-warning'}`}>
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
