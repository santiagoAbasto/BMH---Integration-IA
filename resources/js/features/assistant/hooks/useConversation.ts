import { useCallback, useRef, useState } from 'react';
import { ApiError, apiGet, apiPost, apiStream, apiUpload } from '@/lib/api';
import type {
    AdvisorStatus,
    ChatAttachment,
    ChatMessage,
    ContextPanelData,
    CartAddResult,
    TurnResult,
} from '../types';

interface StartOptions {
    conversationId?: number | null;
}

/**
 * Estado de una conversación con el asesor.
 *
 * Concentra todo el ciclo: crear la conversación, subir fotos, mandar el turno
 * por streaming y acumular el contexto técnico. Los componentes sólo pintan.
 */
export function useConversation({ conversationId: initialId = null }: StartOptions = {}) {
    const [conversationId, setConversationId] = useState<number | null>(initialId);
    const [messages, setMessages] = useState<ChatMessage[]>([]);
    const [status, setStatus] = useState<AdvisorStatus>({ kind: 'idle' });
    const [context, setContext] = useState<ContextPanelData | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(false);

    const abortRef = useRef<AbortController | null>(null);

    const ensureConversation = useCallback(async (): Promise<number> => {
        if (conversationId !== null) {
            return conversationId;
        }

        const created = await apiPost<{ conversation: { id: number }; greeting: string }>(
            '/api/assistant/conversations',
        );

        setConversationId(created.conversation.id);
        setMessages([
            {
                id: `greeting-${created.conversation.id}`,
                role: 'assistant',
                content: created.greeting,
            },
        ]);

        return created.conversation.id;
    }, [conversationId]);

    const load = useCallback(async (id: number) => {
        setLoading(true);
        setError(null);

        try {
            const payload = await apiGet<{
                conversation: { id: number; title: string | null; status: string };
                messages: {
                    id: number;
                    role: 'user' | 'assistant';
                    content: string;
                    created_at: string | null;
                    attachments: ChatAttachment[];
                    candidates: TurnResult['candidates'];
                    candidate_count: number;
                    next_question: TurnResult['next_question'];
                    price: TurnResult['price'];
                    handoff: TurnResult['handoff'];
                    conflicts: TurnResult['conflicts'];
                    vision: TurnResult['vision'];
                    vision_notes: string[];
                    feedback_given: boolean;
                    confirmed_product_id: number | null;
                    cart_added_product_ids: number[];
                }[];
            }>(`/api/assistant/conversations/${id}`);

            setConversationId(payload.conversation.id);
            setMessages(
                payload.messages.map((message) => ({
                    id: message.id,
                    role: message.role,
                    content: message.content,
                    createdAt: message.created_at,
                    attachments: message.attachments,
                    candidates: message.candidates,
                    candidateCount: message.candidate_count,
                    nextQuestion: message.next_question,
                    price: message.price,
                    handoff: message.handoff,
                    conflicts: message.conflicts,
                    vision: message.vision,
                    visionNotes: message.vision_notes,
                    feedbackGiven: message.feedback_given,
                    confirmedProductId: message.confirmed_product_id,
                    cartAddedProductIds: message.cart_added_product_ids,
                })),
            );
        } catch (caught) {
            // Un id guardado que ya no existe o no es de este cliente (sesión
            // cerrada, conversación vencida): no es un error para mostrar, se
            // arranca una conversación nueva y limpia.
            if (caught instanceof ApiError && [403, 404, 410].includes(caught.status)) {
                setConversationId(null);
                setMessages([]);
                return;
            }

            setError(caught instanceof ApiError ? caught.message : 'No pudimos cargar la conversación.');
        } finally {
            setLoading(false);
        }
    }, []);

    /** Sube las fotos y devuelve los ids para adjuntar al turno. */
    const uploadImages = useCallback(
        async (id: number, files: File[]): Promise<ChatAttachment[]> => {
            if (files.length === 0) {
                return [];
            }

            setStatus({ kind: 'uploading', label: 'Subiendo imagen…' });

            const form = new FormData();
            files.forEach((file) => form.append('images[]', file));

            const payload = await apiUpload<{ attachments: ChatAttachment[]; errors: string[] }>(
                `/api/assistant/conversations/${id}/attachments`,
                form,
            );

            if (payload.errors.length > 0 && payload.attachments.length === 0) {
                throw new ApiError(payload.errors[0] ?? 'No pudimos subir la imagen.', 422);
            }

            return payload.attachments;
        },
        [],
    );

    const send = useCallback(
        async (text: string, files: File[] = []) => {
            if (text.trim() === '' && files.length === 0) {
                return;
            }

            setError(null);

            const controller = new AbortController();
            abortRef.current = controller;

            try {
                const id = await ensureConversation();
                const attachments = await uploadImages(id, files);

                const userMessage: ChatMessage = {
                    id: `local-${Date.now()}`,
                    role: 'user',
                    content: text,
                    attachments,
                };

                const placeholderId = `pending-${Date.now()}`;

                setMessages((current) => [
                    ...current,
                    userMessage,
                    { id: placeholderId, role: 'assistant', content: '', pending: true },
                ]);

                setStatus({
                    kind: files.length > 0 ? 'analyzing' : 'searching',
                    label: files.length > 0 ? 'Analizando imagen…' : 'Buscando en catálogo…',
                });

                let streamed = '';

                // Si el servidor se muere a mitad del stream —se le acabó el
                // tiempo de ejecución, se cayó el proceso— el stream termina sin
                // `done` y el globito se queda girando para siempre. Hay que
                // saber si llegó a cerrarse bien.
                let cerrado = false;

                await apiStream(
                    `/api/assistant/conversations/${id}/stream`,
                    { message: text, attachment_ids: attachments.map((a) => a.id) },
                    {
                        signal: controller.signal,
                        onEvent: (event, data) => {
                            if (event === 'status') {
                                const payload = data as { label: string };
                                setStatus({ kind: 'analyzing', label: payload.label });
                                return;
                            }

                            if (event === 'data') {
                                // Los datos duros llegan antes que el texto: las
                                // cards se pintan mientras se escribe la respuesta.
                                const payload = data as Pick<
                                    TurnResult,
                                    | 'candidates'
                                    | 'candidate_count'
                                    | 'price'
                                    | 'context'
                                    | 'next_question'
                                    | 'handoff'
                                > & { vision?: TurnResult['vision']; vision_notes?: string[] };

                                setContext(payload.context);
                                setStatus({
                                    kind: 'writing',
                                    label:
                                        payload.candidate_count > 1
                                            ? `Comparando ${payload.candidate_count} artículos…`
                                            : 'Preparando la respuesta…',
                                });

                                setMessages((current) =>
                                    current.map((message) =>
                                        message.id === placeholderId
                                            ? {
                                                  ...message,
                                                  candidates: payload.candidates,
                                                  candidateCount: payload.candidate_count,
                                                  price: payload.price,
                                                  nextQuestion: payload.next_question,
                                                  handoff: payload.handoff,
                                                  vision: payload.vision,
                                                  visionNotes: payload.vision_notes,
                                              }
                                            : message,
                                    ),
                                );
                                return;
                            }

                            if (event === 'token') {
                                streamed += (data as { text: string }).text;

                                setMessages((current) =>
                                    current.map((message) =>
                                        message.id === placeholderId
                                            ? { ...message, content: streamed }
                                            : message,
                                    ),
                                );
                                return;
                            }

                            if (event === 'done') {
                                cerrado = true;
                                const payload = data as { message: TurnResult['message']; debug?: TurnResult['debug'] };

                                setMessages((current) =>
                                    current.map((message) =>
                                        message.id === placeholderId
                                            ? {
                                                  ...message,
                                                  id: payload.message.id,
                                                  content: payload.message.content,
                                                  createdAt: payload.message.created_at,
                                                  pending: false,
                                                  debug: payload.debug,
                                              }
                                            : message,
                                    ),
                                );
                                setStatus({ kind: 'idle' });
                                return;
                            }

                            if (event === 'error') {
                                cerrado = true;
                                const payload = data as { message: string };
                                setError(payload.message);
                                setMessages((current) => current.filter((m) => m.id !== placeholderId));
                                setStatus({ kind: 'error', label: payload.message });
                            }
                        },
                    },
                );

                if (!cerrado) {
                    const corte =
                        'Se cortó la conexión mientras preparaba la respuesta. Probá de nuevo.';

                    setError(corte);
                    setStatus({ kind: 'error', label: corte });
                    setMessages((current) => current.filter((m) => m.id !== placeholderId));
                }
            } catch (caught) {
                if (controller.signal.aborted) {
                    return;
                }

                const message =
                    caught instanceof ApiError
                        ? caught.message
                        : 'No pudimos conectarnos con el asesor. Probá de nuevo.';

                setError(message);
                setStatus({ kind: 'error', label: message });
                setMessages((current) => current.filter((m) => !m.pending));
            } finally {
                abortRef.current = null;
            }
        },
        [ensureConversation, uploadImages],
    );

    const sendFeedback = useCallback(
        async (
            messageId: number | string,
            productId: number | null,
            wasCorrect: boolean,
            correction?: { reason?: string; expectedCode?: string },
        ) => {
            if (conversationId === null || typeof messageId !== 'number') {
                return;
            }

            try {
                const result = await apiPost<{ ok: boolean; confirmed_product_id: number | null }>(
                    `/api/assistant/conversations/${conversationId}/feedback`, {
                    message_id: messageId,
                    product_id: productId,
                    was_correct: wasCorrect,
                    reason: correction?.reason,
                    expected_code: correction?.expectedCode,
                });

                setMessages((current) =>
                    current.map((m) =>
                        m.id === messageId
                            ? {
                                  ...m,
                                  feedbackGiven: true,
                                  confirmedProductId: result.confirmed_product_id,
                              }
                            : m,
                    ),
                );
            } catch (caught) {
                setError(caught instanceof ApiError ? caught.message : 'No pudimos guardar la confirmación.');
            }
        },
        [conversationId],
    );

    const addToCart = useCallback(
        async (messageId: number | string, productId: number, quantity: number) => {
            if (conversationId === null || typeof messageId !== 'number') {
                return;
            }

            setError(null);

            try {
                const result = await apiPost<CartAddResult>(
                    `/api/assistant/conversations/${conversationId}/cart-items`,
                    { message_id: messageId, product_id: productId, quantity },
                );

                setMessages((current) =>
                    current.map((message) =>
                        message.id === messageId
                            ? {
                                  ...message,
                                  cartAddedProductIds: Array.from(
                                      new Set([...(message.cartAddedProductIds ?? []), result.item.product_id]),
                                  ),
                              }
                            : message,
                    ),
                );
            } catch (caught) {
                setError(caught instanceof ApiError ? caught.message : 'No pudimos agregar la pieza al carrito.');
            }
        },
        [conversationId],
    );

    /** Enseñar conversando: guarda una entrada pendiente y muestra la confirmación. */
    const teach = useCallback(
        async (text: string, files: File[] = []) => {
            if (text.trim() === '') {
                return;
            }

            setError(null);

            try {
                const id = await ensureConversation();
                const attachments = await uploadImages(id, files);

                setMessages((current) => [
                    ...current,
                    { id: `teach-user-${Date.now()}`, role: 'user', content: text, attachments },
                ]);
                setStatus({ kind: 'writing', label: 'Anotando lo que me enseñás…' });

                const result = await apiPost<{ ok: boolean; message: string }>(
                    `/api/assistant/conversations/${id}/teach`,
                    { message: text, attachment_ids: attachments.map((a) => a.id) },
                );

                setMessages((current) => [
                    ...current,
                    { id: `teach-reply-${Date.now()}`, role: 'assistant', content: result.message },
                ]);
                setStatus({ kind: 'idle' });
            } catch (caught) {
                setError(caught instanceof ApiError ? caught.message : 'No pudimos guardar la enseñanza.');
                setStatus({ kind: 'idle' });
            }
        },
        [ensureConversation, uploadImages],
    );

    const requestHuman = useCallback(async () => {
        if (conversationId === null) {
            return;
        }

        try {
            const payload = await apiPost<{ message: string }>(
                `/api/assistant/conversations/${conversationId}/handoff`,
            );

            setMessages((current) => [
                ...current,
                { id: `handoff-${Date.now()}`, role: 'assistant', content: payload.message },
            ]);
        } catch (caught) {
            setError(caught instanceof ApiError ? caught.message : 'No pudimos derivar la consulta.');
        }
    }, [conversationId]);

    const reset = useCallback(() => {
        abortRef.current?.abort();
        setConversationId(null);
        setMessages([]);
        setContext(null);
        setError(null);
        setStatus({ kind: 'idle' });
    }, []);

    return {
        conversationId,
        messages,
        status,
        context,
        error,
        loading,
        send,
        load,
        reset,
        sendFeedback,
        addToCart,
        requestHuman,
        teach,
        dismissError: () => setError(null),
    };
}
