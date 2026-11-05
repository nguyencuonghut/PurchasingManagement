<script setup>
import { computed, ref, watch } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import { useToast } from 'primevue/usetoast';
import Button from 'primevue/button';
import Tag from 'primevue/tag';
import Toast from 'primevue/toast';

const props = defineProps({
    backupStatus: {
        type: Object,
        required: true,
    },
});

const toast = useToast();
const page = usePage();
const isLoading = ref(false);

// Thông báo thật từ server (lỗi backup, đang có backup khác chạy...). immediate: hiện cả khi trang vừa được nạp lại sau lỗi.
const flash = computed(() => page.props.flash);
watch(
    flash,
    (val) => {
        if (val?.message) {
            toast.add({
                severity: val.type === 'error' ? 'error' : 'success',
                summary: val.type === 'error' ? 'Lỗi' : 'Thành công',
                detail: val.message,
                life: 8000,
            });
        }
    },
    { immediate: true }
);

const levelTag = computed(() => {
    switch (props.backupStatus.level) {
        case 'ok':
            return { severity: 'success', label: 'Bình thường' };
        case 'unknown':
            return { severity: 'warn', label: 'Chưa đọc được' };
        default:
            return { severity: 'danger', label: 'Cần chú ý' };
    }
});

const formatDateTime = (iso) => {
    if (!iso) return 'Chưa có';
    const d = new Date(iso);
    return isNaN(d.getTime())
        ? 'Không hợp lệ'
        : d.toLocaleString('vi-VN', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' });
};

const formatAge = (minutes) => {
    if (minutes === null || minutes === undefined) return '';
    if (minutes < 1) return 'vừa xong';
    if (minutes < 60) return `${minutes} phút trước`;
    const hours = Math.floor(minutes / 60);
    if (hours < 48) return `${hours} giờ ${minutes % 60} phút trước`;
    return `${Math.floor(hours / 24)} ngày trước`;
};

const formatSize = (bytes) => {
    if (!bytes) return '';
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(0)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
};

const performBackup = () => {
    if (isLoading.value) return;

    isLoading.value = true;

    // Dùng window.location để tải file. Nếu server báo lỗi thì trang được nạp lại và hiện thông báo ở trên.
    window.location.href = '/backup/download';

    setTimeout(() => {
        isLoading.value = false;
    }, 5000);
};
</script>

<template>
    <Head title="Backup Hệ Thống" />
    <Toast />

    <div class="grid">
        <div class="col-12">
            <div class="card">
                <div class="flex align-items-center justify-content-between mb-4">
                    <h5 class="m-0">Trạng thái backup tự động</h5>
                    <Tag :severity="levelTag.severity" :value="levelTag.label" />
                </div>

                <div class="text-600 line-height-3 mb-4">
                    Hệ thống backup chạy ngoài ứng dụng: máy chủ tạo bản DB mỗi giờ, và NAS tự kéo bản DB cùng file tải lên về
                    để lưu. Trang này chỉ hiển thị tình trạng đó.
                </div>

                <div
                    v-if="backupStatus.messages.length"
                    class="p-3 border-round mb-4 line-height-3"
                    :class="backupStatus.level === 'unknown' ? 'bg-orange-100 text-orange-900' : 'bg-red-100 text-red-900'"
                >
                    <div v-for="(m, i) in backupStatus.messages" :key="i">
                        <i class="pi pi-exclamation-triangle mr-2"></i>{{ m }}
                    </div>
                </div>

                <div class="grid">
                    <div class="col-12 md:col-4">
                        <div class="text-500 mb-1">Bản DB hoàn tất mới nhất</div>
                        <template v-if="backupStatus.latest">
                            <div class="font-medium text-900">{{ formatDateTime(backupStatus.latest.at) }}</div>
                            <div class="text-600 text-sm">
                                {{ formatAge(backupStatus.latest.age_minutes) }}
                                <span v-if="backupStatus.latest.size"> · {{ formatSize(backupStatus.latest.size) }}</span>
                            </div>
                        </template>
                        <div v-else class="font-medium text-900">Chưa có</div>
                    </div>

                    <div class="col-12 md:col-4">
                        <div class="text-500 mb-1">NAS kéo bản DB lần cuối</div>
                        <template v-if="backupStatus.heartbeats.db.exists">
                            <div class="font-medium text-900">{{ formatDateTime(backupStatus.heartbeats.db.last_at) }}</div>
                            <div class="text-sm" :class="backupStatus.heartbeats.db.stale ? 'text-red-600' : 'text-600'">
                                {{ formatAge(backupStatus.heartbeats.db.age_minutes) }}
                            </div>
                        </template>
                        <div v-else class="font-medium text-red-600">Chưa từng kết nối</div>
                    </div>

                    <div class="col-12 md:col-4">
                        <div class="text-500 mb-1">NAS kéo file tải lên lần cuối</div>
                        <template v-if="backupStatus.heartbeats.up.exists">
                            <div class="font-medium text-900">{{ formatDateTime(backupStatus.heartbeats.up.last_at) }}</div>
                            <div class="text-sm" :class="backupStatus.heartbeats.up.stale ? 'text-red-600' : 'text-600'">
                                {{ formatAge(backupStatus.heartbeats.up.age_minutes) }}
                            </div>
                        </template>
                        <div v-else class="font-medium text-600">Chưa cấu hình</div>
                    </div>
                </div>

                <div class="text-500 text-sm mt-4">
                    Số bản DB đang giữ trên máy chủ: {{ backupStatus.completed_count }}.
                    Cảnh báo khi quá {{ backupStatus.stale_minutes }} phút chưa có bản mới hoặc NAS chưa kéo.
                </div>
            </div>
        </div>

        <div class="col-12">
            <div class="card">
                <h5 class="mb-4">Tải backup thủ công</h5>

                <div class="p-fluid">
                    <div class="field">
                        <div class="text-600 line-height-3 mb-3">
                            Tạo ngay một file ZIP và tải về máy của bạn, gồm:
                        </div>
                        <ul class="text-600 line-height-3 mb-4 ml-3">
                            <li>• Cơ sở dữ liệu (MySQL dump)</li>
                            <li>• File cấu hình (.env)</li>
                        </ul>
                        <div class="text-600 line-height-3 mb-4">
                            File tải lên (supplier_reports, proposal_files) <strong>không</strong> nằm trong bản này vì đã được
                            NAS sao lưu liên tục.
                        </div>
                    </div>

                    <div class="field">
                        <div class="p-3 surface-100 border-round text-600 line-height-3 mb-4">
                            <i class="pi pi-exclamation-triangle text-orange-500 mr-2"></i>
                            <strong>Lưu ý:</strong> file ZIP chứa <strong>.env có mật khẩu</strong>. Chỉ lưu ở nơi an toàn, không
                            gửi qua email hoặc chat, và xóa khi không còn cần.
                        </div>
                    </div>

                    <div class="flex justify-content-center">
                        <Button
                            @click="performBackup"
                            :loading="isLoading"
                            :disabled="isLoading"
                            class="p-button-lg"
                            icon="pi pi-cloud-download"
                            :label="isLoading ? 'Đang tạo...' : 'Tải backup (DB + .env)'"
                            severity="success"
                        />
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.card {
    box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
}

.p-button-lg {
    font-size: 1.2rem;
    padding: 0.875rem 2rem;
}
</style>
