"use client";

import { useActionDialog } from "@/components/action-dialog";
import { useBulkDelete, BulkToolbar, BulkCheckbox } from "@/components/bulk-delete";
import { useToast } from "@/components/toast";

import { useRouter } from "next/navigation";
import { useCallback, useEffect, useRef, useState } from "react";

import {
  adminRequest,
  clearAdminSession,
  getAdminSession,
} from "@/lib/admin";
import { useModalDialog } from "@/lib/use-modal-dialog";

type Message = {
  id: number;
  name: string;
  email: string;
  message: string;
  is_read: number;
  created_at: string;
};

type MessagesResponse = {
  data: Message[];
  meta: {
    page: number;
    per_page: number;
    total: number;
    pages: number;
  };
};

export default function MessagesClient() {
  const { confirmAction } = useActionDialog();
  const toast = useToast();
  const router = useRouter();
  const [messages, setMessages] = useState<Message[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [page, setPage] = useState(1);
  const [meta, setMeta] = useState<MessagesResponse["meta"] | null>(null);
  const [filter, setFilter] = useState<"all" | "unread" | "read">("all");
  const [viewMessage, setViewMessage] = useState<Message | null>(null);

  const sessionExpired = useCallback(() => {
    setError("Your session has expired. Please sign in again.");
    clearAdminSession();
    router.replace("/admin/login");
  }, [router]);

  // Bumped by mutation handlers to refetch with the same page/filter.
  const [reloadKey, setReloadKey] = useState(0);
  const bulk = useBulkDelete({ scope: `${filter}-${page}`, label: "messages", path: "/api/admin/messages",
    items: messages.map((message) => ({ id: message.id, label: `#${message.id} · ${message.name}` })),
    onFinished: () => setReloadKey((key) => key + 1) });

  const isViewOpen = viewMessage !== null;
  const messageContainerRef = useRef<HTMLDivElement | null>(null);
  const messageDialogRef = useRef<HTMLDivElement | null>(null);

  useModalDialog<HTMLDivElement>({
    open: isViewOpen,
    onClose: closeView,
    containerRef: messageContainerRef,
    dialogRef: messageDialogRef,
  });
  function openView(message: Message) {
    setViewMessage(message);
  }
  function closeView() {
    setViewMessage(null);
  }

  // Data loads inline in the effect with state updates confined to promise
  // continuations (react-hooks/set-state-in-effect). A missing session here
  // needs no local handling — the admin shell already redirects to login.
  useEffect(() => {
    const session = getAdminSession();
    if (session === null) {
      // No local handling: the admin shell redirects logged-out admins.
      return;
    }
    let cancelled = false;

    const statusParam = filter === "all" ? "" : `&status=${filter}`;
    adminRequest(`/api/admin/messages?page=${page}&per_page=20${statusParam}`, session)
      .then(async (response) => {
        if (cancelled) return;
        if (response.status === 401) {
          sessionExpired();
          return;
        }
        if (!response.ok) {
          throw new Error("Failed to fetch messages");
        }
        const result: MessagesResponse = await response.json();
        setMessages(result.data);
        setMeta(result.meta);
        setError(null);
      })
      .catch((err: unknown) => {
        if (!cancelled) {
          setError(err instanceof Error ? err.message : "Failed to load messages");
        }
      })
      .finally(() => {
        if (!cancelled) {
          setLoading(false);
        }
      });

    return () => {
      cancelled = true;
    };
  }, [page, filter, reloadKey, sessionExpired]);

  async function markAsRead(id: number) {
    const session = getAdminSession();
    if (session === null) {
      clearAdminSession();
      router.replace("/admin/login");
      return;
    }

    try {
      const response = await adminRequest(
        `/api/admin/messages/${id}/mark-read`,
        session,
        { method: "PUT" },
      );

      if (response.status === 401) {
        clearAdminSession();
        router.replace("/admin/login");
        return;
      }

      if (response.ok) {
        toast.success("Message marked as read.");
        setReloadKey((key) => key + 1);
      } else {
        toast.error("Failed to mark message as read.");
      }
    } catch (err) {
      toast.error("Failed to mark message as read.");
      console.error("Failed to mark as read", err);
    }
  }

  async function deleteMessage(id: number) {
    if (!(await confirmAction("Delete this message permanently?"))) return;

    const session = getAdminSession();
    if (session === null) {
      clearAdminSession();
      router.replace("/admin/login");
      return;
    }

    try {
      const response = await adminRequest(`/api/admin/messages/${id}`, session, {
        method: "DELETE",
      });

      if (response.status === 401) {
        clearAdminSession();
        router.replace("/admin/login");
        return;
      }

      if (response.ok) {
        toast.success("Message deleted.");
        setReloadKey((key) => key + 1);
      } else {
        toast.error("Failed to delete message.");
      }
    } catch (err) {
      toast.error("Failed to delete message.");
      console.error("Failed to delete message", err);
    }
  }

  if (loading) {
    return (
      <div className="p-6">
        <p className="text-sm text-neutral-500">Loading messages...</p>
      </div>
    );
  }

  if (error) {
    return (
      <div className="p-6">
        <p className="text-sm text-red-600">{error}</p>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <div>
        <h1 className="font-serif text-2xl font-medium tracking-tight text-neutral-900 sm:text-3xl">Contact Messages</h1>
        <p className="mt-1 text-sm text-neutral-500">
          {meta !== null ? `${meta.total} message${meta.total === 1 ? "" : "s"}` : "Customer inquiries from the storefront"}
        </p>
      </div>

      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex flex-wrap gap-2" role="group" aria-label="Filter messages by status">
          <button
            type="button"
            onClick={() => { setFilter("all"); setPage(1); }}
            className={`rounded-full px-3.5 py-1.5 text-xs font-medium transition-colors ${
              filter === "all"
                ? "bg-neutral-900 text-white"
                : "border border-neutral-200 bg-white text-neutral-600 hover:border-neutral-900 hover:text-neutral-900"
            }`}
          >
            All
          </button>
          <button
            type="button"
            onClick={() => { setFilter("unread"); setPage(1); }}
            className={`rounded-full px-3.5 py-1.5 text-xs font-medium transition-colors ${
              filter === "unread"
                ? "bg-neutral-900 text-white"
                : "border border-neutral-200 bg-white text-neutral-600 hover:border-neutral-900 hover:text-neutral-900"
            }`}
          >
            Unread
          </button>
          <button
            type="button"
            onClick={() => { setFilter("read"); setPage(1); }}
            className={`rounded-full px-3.5 py-1.5 text-xs font-medium transition-colors ${
              filter === "read"
                ? "bg-neutral-900 text-white"
                : "border border-neutral-200 bg-white text-neutral-600 hover:border-neutral-900 hover:text-neutral-900"
            }`}
          >
            Read
          </button>
        </div>

        <BulkToolbar bulk={bulk} mobileClass="" />
      </div>

      {messages.length === 0 ? (
        <p className="rounded-xl border border-neutral-200 bg-white py-12 text-center text-sm text-neutral-500">
          No messages found.
        </p>
      ) : (
        <>
          <div className="space-y-4">
            {messages.map((message) => (
              <div
                key={message.id}
                className={`rounded-xl border p-5 shadow-xs ${
                  message.is_read === 0
                    ? "border-blue-200 bg-blue-50/50"
                    : "border-neutral-200 bg-white"
                }`}
              >
                <div className="mb-3 flex items-start justify-between gap-4">
                  <div className="flex items-start gap-3">
                    <div className="pt-1">
                      <BulkCheckbox bulk={bulk} id={message.id} label={`message #${message.id} from ${message.name}`} />
                    </div>
                    <div>
                      <p className="font-medium text-neutral-900">{message.name}</p>
                      <p className="text-sm text-neutral-600">{message.email}</p>
                      <p className="text-xs text-neutral-500">
                        {new Date(message.created_at).toLocaleString()}
                      </p>
                    </div>
                  </div>
                  <span
                    className={`inline-block shrink-0 rounded border px-2 py-0.5 text-xs font-medium ${
                      message.is_read === 0
                        ? "border-blue-200 bg-blue-50 text-blue-700"
                        : "border-neutral-200 bg-neutral-100 text-neutral-600"
                    }`}
                  >
                    {message.is_read === 0 ? "Unread" : "Read"}
                  </span>
                </div>

                <p className="mb-3 text-sm text-neutral-700">{message.message}</p>

                <div className="flex flex-wrap gap-3">
                  <button
                    onClick={() => openView(message)}
                    className="text-sm text-neutral-600 hover:underline"
                  >
                    View
                  </button>
                  {message.is_read === 0 && (
                    <button
                      onClick={() => markAsRead(message.id)}
                      className="text-sm text-blue-600 hover:underline"
                    >
                      Mark as Read
                    </button>
                  )}
                  <a
                    href={`mailto:${message.email}`}
                    className="text-sm text-neutral-600 hover:underline"
                  >
                    Reply via Email
                  </a>
                  <button
                    onClick={() => deleteMessage(message.id)}
                    className="text-sm text-red-600 hover:underline"
                  >
                    Delete
                  </button>
                </div>
              </div>
            ))}
          </div>

          {meta && meta.pages > 1 && (
            <div className="mt-4 flex items-center justify-between">
              <p className="text-sm text-neutral-600">
                Page {meta.page} of {meta.pages} ({meta.total} total)
              </p>
              <div className="flex gap-2">
                <button
                  onClick={() => setPage((p) => Math.max(1, p - 1))}
                  disabled={page === 1}
                  className="rounded border border-neutral-300 px-3 py-1 text-sm disabled:opacity-50"
                >
                  Previous
                </button>
                <button
                  onClick={() => setPage((p) => Math.min(meta.pages, p + 1))}
                  disabled={page === meta.pages}
                  className="rounded border border-neutral-300 px-3 py-1 text-sm disabled:opacity-50"
                >
                  Next
                </button>
              </div>
            </div>
          )}
        </>
      )}

      {isViewOpen && viewMessage && (
        <div
          ref={messageContainerRef}
          className="fixed inset-0 z-50 flex items-center justify-center p-4"
        >
          <button
            type="button"
            aria-label="Close message details"
            aria-hidden="true"
            tabIndex={-1}
            onClick={closeView}
            className="absolute inset-0 bg-black/40"
          />
          <div
            ref={messageDialogRef}
            role="dialog"
            aria-modal="true"
            aria-labelledby="message-dialog-title"
            tabIndex={-1}
            className="relative max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-xl bg-white p-6 shadow-xl"
          >
            <div className="flex items-start justify-between gap-4">
              <div>
                <h2 id="message-dialog-title" className="font-serif text-xl">{viewMessage.name}</h2>
                <p className="mt-1 break-all text-sm text-neutral-500">{viewMessage.email}</p>
              </div>
              <button
                type="button"
                aria-label="Close"
                onClick={closeView}
                className="rounded-md p-1 text-neutral-500 hover:bg-neutral-100 hover:text-neutral-900"
              >
                <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
                  <path d="M6 6L18 18M18 6L6 18" strokeLinecap="round" />
                </svg>
              </button>
            </div>
            <dl className="mt-4 space-y-3 text-sm">
              <div className="flex justify-between gap-4">
                <dt className="text-neutral-500">Status</dt>
                <dd>
                  <span className={`rounded px-2 py-1 text-xs font-medium ${viewMessage.is_read === 0 ? "bg-blue-100 text-blue-700" : "bg-neutral-100 text-neutral-600"}`}>
                    {viewMessage.is_read === 0 ? "Unread" : "Read"}
                  </span>
                </dd>
              </div>
              <div className="flex justify-between gap-4">
                <dt className="text-neutral-500">Date</dt>
                <dd>{new Date(viewMessage.created_at).toLocaleString()}</dd>
              </div>
            </dl>
            <div className="mt-4 rounded-lg border border-neutral-200 p-4">
              <h3 className="text-xs font-medium uppercase tracking-wide text-neutral-500">Message</h3>
              <p className="mt-2 whitespace-pre-line break-words text-sm text-neutral-700">{viewMessage.message}</p>
            </div>
            <div className="mt-4 flex gap-2">
              <a
                href={`mailto:${viewMessage.email}`}
                className="rounded-md border border-neutral-300 px-3 py-1.5 text-sm font-medium text-neutral-700 hover:bg-neutral-50"
              >
                Reply via Email
              </a>
              <button
                type="button"
                onClick={closeView}
                className="rounded-md bg-neutral-900 px-4 py-1.5 text-sm font-medium text-white hover:bg-neutral-700"
              >
                Close
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
