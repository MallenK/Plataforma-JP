<?php

namespace App\Models;

use CodeIgniter\Model;

class NotificationModel extends Model
{
    protected $table            = 'notifications';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps    = false;

    // source_type/source_id = a dónde lleva la notificación al pulsarla
    // (campanita y /notificaciones). Sin ellos en allowedFields CodeIgniter
    // los descartaba en silencio y nunca se guardaban (TICKET-010).
    protected $allowedFields = [
        'sender_id', 'type', 'title', 'body',
        'file_path', 'file_name', 'file_size', 'created_at',
        'source_type', 'source_id',
    ];

    public const SOURCE_TICKET       = 'ticket';
    public const SOURCE_CONVERSATION = 'conversation';
    public const SOURCE_CLASS        = 'class';
    public const SOURCE_BONO         = 'bono';
    public const SOURCE_ORG_TASK     = 'org_task';
    public const SOURCE_ORG_EVENT    = 'org_event';
    public const SOURCE_PLAYER       = 'player';

    /**
     * Inserta una notificación y sus destinatarios en una sola operación.
     * Devuelve el ID de la notificación creada.
     */
    public function createWithRecipients(array $data, array $recipientIds, bool $respectPreferences = true): int
    {
        $data['created_at'] = date('Y-m-d H:i:s');

        // Preferencias de cada destinatario (Configuración → Notificaciones): quien apagó la
        // categoría no recibe la notificación en el centro de notificaciones ni, por tanto, el push.
        $pushRecipientIds = $recipientIds;
        if ($respectPreferences && $recipientIds !== []) {
            $muted = (new NotificationPreferenceModel())->mutedFor($recipientIds, NotificationPreferenceModel::categoryFor($data));
            $recipientIds     = array_values(array_diff($recipientIds, $muted['in_app_off']));
            $pushRecipientIds = array_values(array_diff($recipientIds, $muted['push_off']));

            // Todos los destinatarios la tienen apagada: no se crea ni una notificación huérfana.
            if ($recipientIds === []) {
                return 0;
            }
        }

        if (isset($data['source_type'])) {
            $data = self::prepareSource($data, $this->db->fieldExists('source_type', $this->table));
        }

        $result = $this->insert($data, true);

        // `false` significa error de insert; 0 puede ocurrir en TiDB con AUTO_INCREMENT roto.
        // En ambos casos no insertamos destinatarios (no hay notificación válida).
        if ($result === false) {
            return 0;
        }

        $notifId = (int) $result;

        if (!empty($recipientIds)) {
            $rows = array_map(fn($rid) => [
                'notification_id' => $notifId,
                'recipient_id'    => $rid,
                'read_at'         => null,
            ], array_unique($recipientIds));

            $this->db->table('notification_recipients')->insertBatch($rows);

            // Push real a los dispositivos suscritos (se envía tras la respuesta; no falla nunca).
            \App\Services\PushService::queueForNotification($notifId, $data, $pushRecipientIds);
        }

        return $notifId;
    }

    /**
     * Enlace al origen de una notificación (mismo destino que la campanita
     * en components/navbar.php), o null si no tiene.
     *
     * $viewerRole es el rol de QUIEN abre el aviso: la ficha de un bono es solo de
     * administración, así que el resto (también si no se sabe el rol) va a «Mis bonos».
     *
     * @return array{path: string, label: string, icon: string}|null
     */
    public static function sourceLink(array $notification, ?string $viewerRole = null): ?array
    {
        $id = (int) ($notification['source_id'] ?? 0);
        if ($id <= 0) {
            return null;
        }

        if (($notification['source_type'] ?? null) === self::SOURCE_BONO && !in_array($viewerRole, ['superadmin', 'admin'], true)) {
            return ['path' => 'perfil#mis-bonos', 'label' => 'Ver mis bonos', 'icon' => 'bi-ticket-perforated'];
        }

        return match ($notification['source_type'] ?? null) {
            self::SOURCE_TICKET       => ['path' => 'tickets/' . $id, 'label' => 'Ver ticket', 'icon' => 'bi-life-preserver'],
            self::SOURCE_CONVERSATION => ['path' => 'mensajes?conv=' . $id, 'label' => 'Ir a la conversación', 'icon' => 'bi-chat-dots'],
            self::SOURCE_CLASS        => ['path' => 'clases/' . $id, 'label' => 'Ver clase', 'icon' => 'bi-calendar3'],
            self::SOURCE_BONO         => ['path' => 'bonos/' . $id, 'label' => 'Ver bono', 'icon' => 'bi-ticket-perforated'],
            self::SOURCE_ORG_TASK     => ['path' => 'organizacion?tarea=' . $id, 'label' => 'Ver tarea', 'icon' => 'bi-kanban'],
            self::SOURCE_ORG_EVENT    => ['path' => 'organizacion?evento=' . $id, 'label' => 'Ver evento', 'icon' => 'bi-calendar-event'],
            self::SOURCE_PLAYER       => ['path' => 'alumnos/' . $id . '#anotaciones', 'label' => 'Ver alumno', 'icon' => 'bi-person'],
            default                   => null,
        };
    }

    /**
     * Normaliza el origen de la notificación. Si la BD aún no tiene las
     * columnas (entorno sin la migración 2026-09-16-000001), se quita el
     * origen: la notificación se envía igual, solo que sin enlace, en vez de
     * fallar el INSERT y perder el aviso.
     */
    public static function prepareSource(array $data, bool $columnsExist): array
    {
        $valid = in_array($data['source_type'] ?? null, [self::SOURCE_TICKET, self::SOURCE_CONVERSATION, self::SOURCE_CLASS, self::SOURCE_BONO, self::SOURCE_ORG_TASK, self::SOURCE_ORG_EVENT, self::SOURCE_PLAYER], true)
            && (int) ($data['source_id'] ?? 0) > 0;

        if (!$columnsExist || !$valid) {
            if ($valid) {
                log_message('warning', '[NotificationModel] notifications sin columnas source_type/source_id: se guarda sin enlace. Ejecutar la migración 2026-09-16-000001.');
            }
            unset($data['source_type'], $data['source_id']);
            return $data;
        }

        $data['source_id'] = (int) $data['source_id'];
        return $data;
    }

    /**
     * Devuelve las notificaciones de un usuario paginadas, con datos del remitente.
     */
    public function getForUser(int $userId, int $limit = 20, int $offset = 0): array
    {
        return $this->db->table('notification_recipients nr')
            ->select('n.*, nr.read_at AS recipient_read_at, nr.id AS recipient_row_id,
                      u.name AS sender_name, u.avatar AS sender_avatar, u.role AS sender_role')
            ->join('notifications n', 'n.id = nr.notification_id')
            ->join('users u', 'u.id = n.sender_id')
            ->where('nr.recipient_id', $userId)
            ->orderBy('n.created_at', 'DESC')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();
    }

    /**
     * Una notificación para su pantalla de detalle, solo si $userId es su
     * destinatario o su remitente (misma regla que la descarga del adjunto).
     * Devuelve null si no existe O si no tiene permiso: el llamador responde
     * 404 en ambos casos para no revelar qué ids existen.
     *
     * Añade: sender_name/avatar/role, is_recipient, is_sender, recipient_read_at
     * (null si no es destinatario) y, para el remitente, recipient_count/read_count.
     */
    public function findForViewer(int $id, int $userId): ?array
    {
        if ($id <= 0 || $userId <= 0) {
            return null;
        }

        $notif = $this->db->table('notifications n')
            ->select('n.*, u.name AS sender_name, u.avatar AS sender_avatar, u.role AS sender_role')
            ->join('users u', 'u.id = n.sender_id', 'left')
            ->where('n.id', $id)
            ->get()
            ->getRowArray();

        if (!$notif) {
            return null;
        }

        $row = $this->db->table('notification_recipients')
            ->select('read_at')
            ->where('notification_id', $id)
            ->where('recipient_id', $userId)
            ->get()
            ->getRowArray();

        $isRecipient = $row !== null;
        $isSender    = (int) $notif['sender_id'] === $userId;

        if (!$isRecipient && !$isSender) {
            return null;
        }

        $notif['is_recipient']       = $isRecipient;
        $notif['is_sender']          = $isSender;
        $notif['recipient_read_at']  = $row['read_at'] ?? null;

        if ($isSender) {
            $stats = $this->db->table('notification_recipients')
                ->select('COUNT(id) AS recipient_count, SUM(read_at IS NOT NULL) AS read_count')
                ->where('notification_id', $id)
                ->get()
                ->getRowArray();
            $notif['recipient_count'] = (int) ($stats['recipient_count'] ?? 0);
            $notif['read_count']      = (int) ($stats['read_count'] ?? 0);
        }

        return $notif;
    }

    /**
     * Cuenta las no leídas de un usuario.
     */
    public function countUnread(int $userId): int
    {
        return (int) $this->db->table('notification_recipients')
            ->where('recipient_id', $userId)
            ->where('read_at IS NULL')
            ->countAllResults();
    }

    /**
     * Devuelve las notificaciones enviadas por un usuario (para admins/superadmins).
     */
    public function getSentByUser(int $userId, int $limit = 20, int $offset = 0): array
    {
        return $this->db->table('notifications n')
            ->select('n.*, COUNT(nr.id) AS recipient_count,
                      SUM(nr.read_at IS NOT NULL) AS read_count')
            ->join('notification_recipients nr', 'nr.notification_id = n.id', 'left')
            ->where('n.sender_id', $userId)
            ->groupBy('n.id')
            ->orderBy('n.created_at', 'DESC')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();
    }

    /**
     * Cuenta las notificaciones creadas por un remitente en los últimos
     * $minutes minutos (anti-spam / rate-limit del envío).
     */
    public function countRecentBySender(int $senderId, int $minutes): int
    {
        $since = date('Y-m-d H:i:s', time() - $minutes * 60);

        return (int) $this->db->table('notifications')
            ->where('sender_id', $senderId)
            ->where('created_at >=', $since)
            ->countAllResults();
    }

    /**
     * Marca como leída una notificación específica para un usuario.
     */
    public function markRead(int $userId, int $notificationId): void
    {
        $this->db->table('notification_recipients')
            ->where('recipient_id', $userId)
            ->where('notification_id', $notificationId)
            ->where('read_at IS NULL')
            ->update(['read_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * Marca como leídas las notificaciones de un usuario que apuntan a un recurso
     * (conversación, ticket, clase, bono). Se llama al ENTRAR en ese recurso por
     * cualquier camino, para que la campanita no siga contando algo ya visto.
     * Nunca lanza: marcar como leído es secundario.
     */
    public function markReadBySource(int $userId, string $sourceType, int $sourceId): void
    {
        if ($userId <= 0 || $sourceId <= 0) {
            return;
        }
        try {
            $rows = $this->db->table('notification_recipients nr')
                ->select('nr.id')
                ->join('notifications n', 'n.id = nr.notification_id')
                ->where('nr.recipient_id', $userId)
                ->where('nr.read_at IS NULL')
                ->where('n.source_type', $sourceType)
                ->where('n.source_id', $sourceId)
                ->get()->getResultArray();
            if ($rows === []) {
                return;
            }
            $this->db->table('notification_recipients')
                ->whereIn('id', array_column($rows, 'id'))
                ->update(['read_at' => date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            log_message('warning', '[NotificationModel] markReadBySource: ' . $e->getMessage());
        }
    }

    /**
     * Marca todas las notificaciones de un usuario como leídas.
     */
    public function markAllRead(int $userId): void
    {
        $this->db->table('notification_recipients')
            ->where('recipient_id', $userId)
            ->where('read_at IS NULL')
            ->update(['read_at' => date('Y-m-d H:i:s')]);
    }
}
