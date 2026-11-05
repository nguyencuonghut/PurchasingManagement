<template>
    <Head title="Auto Backup Configuration" />

    <div class="card">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-6">
            <div>
                <h1 class="text-2xl sm:text-3xl font-bold">Auto Backup</h1>
            </div>
            <Button
                @click="showCreateModal = true"
                icon="pi pi-plus"
                :label="'Tạo Backup Mới'"
                class="p-button-primary w-full sm:w-auto"
                size="small"
                :disabled="!appBackupEnabled"
            />
        </div>

        <div v-if="!appBackupEnabled" class="p-3 border-round mb-6 bg-blue-100 text-blue-900 line-height-3">
            <i class="pi pi-info-circle mr-2"></i>
            Backup tự động trong ứng dụng đã <strong>tạm dừng</strong>: hệ thống đã chuyển sang backup về NAS (DB mỗi giờ và
            file tải lên). Các cấu hình dưới đây chỉ còn để xem lịch sử, không thể kích hoạt hay chạy.
            Xem trạng thái thật ở trang <a href="/backup" class="font-medium">Backup thủ công</a>.
        </div>

            <!-- Content -->
            <div>
                <!-- Stats Cards -->
                <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-6 mb-6 sm:mb-8">
                    <Card class="hover:shadow-md transition-shadow">
                        <template #content>
                            <div class="flex flex-col sm:flex-row sm:items-center">
                                <div class="p-2 bg-green-100 rounded-lg mb-2 sm:mb-0 self-start">
                                    <i class="pi pi-check-circle text-green-600 text-xl sm:text-2xl"></i>
                                </div>
                                <div class="sm:ml-4">
                                    <p class="text-xs sm:text-sm font-medium text-muted-color">Hoạt động</p>
                                    <p class="text-xl sm:text-2xl font-semibold">{{ activeConfigs }}</p>
                                </div>
                            </div>
                        </template>
                    </Card>

                    <Card class="hover:shadow-md transition-shadow">
                        <template #content>
                            <div class="flex flex-col sm:flex-row sm:items-center">
                                <div class="p-2 bg-blue-100 rounded-lg mb-2 sm:mb-0 self-start">
                                    <i class="pi pi-cloud-download text-blue-600 text-xl sm:text-2xl"></i>
                                </div>
                                <div class="sm:ml-4">
                                    <p class="text-xs sm:text-sm font-medium text-muted-color">Tổng Backup</p>
                                    <p class="text-xl sm:text-2xl font-semibold">{{ totalBackups }}</p>
                                </div>
                            </div>
                        </template>
                    </Card>

                    <Card class="hover:shadow-md transition-shadow">
                        <template #content>
                            <div class="flex flex-col sm:flex-row sm:items-center">
                                <div class="p-2 bg-yellow-100 rounded-lg mb-2 sm:mb-0 self-start">
                                    <i class="pi pi-clock text-yellow-600 text-xl sm:text-2xl"></i>
                                </div>
                                <div class="sm:ml-4">
                                    <p class="text-xs sm:text-sm font-medium text-muted-color">Thành công gần nhất</p>
                                    <p class="text-xs sm:text-sm font-semibold truncate">{{ lastBackupTime }}</p>
                                </div>
                            </div>
                        </template>
                    </Card>

                    <Card v-if="googleDriveEnabled" class="hover:shadow-md transition-shadow">
                        <template #content>
                            <div class="flex flex-col sm:flex-row sm:items-center">
                                <div class="p-2 bg-purple-100 rounded-lg mb-2 sm:mb-0 self-start">
                                    <i class="pi pi-google text-purple-600 text-xl sm:text-2xl"></i>
                                </div>
                                <div class="sm:ml-4">
                                    <p class="text-xs sm:text-sm font-medium text-muted-color">Google Drive</p>
                                    <p class="text-xs sm:text-sm font-semibold" :class="googleDriveConnected ? 'text-green-600' : 'text-red-600'">
                                        {{ googleDriveConnected ? `${googleDriveConfigsCount} cấu hình` : 'Chưa có cấu hình' }}
                                    </p>
                                </div>
                            </div>
                        </template>
                    </Card>
                </div>

                <!-- Backup Configurations -->
                <Card>
                    <template #title>
                        <div class="flex items-center justify-between">
                            <h2 class="text- font-bold">Cấu hình Backup</h2>
                        </div>
                    </template>
                    <template #content>
                        <div v-if="configurations.length === 0" class="text-center py-12">
                            <i class="pi pi-users text-6xl text-muted-color mb-4"></i>
                            <h3 class="mt-2 text-sm font-medium">Chưa có cấu hình backup</h3>
                            <p class="mt-1 text-sm text-muted-color">Bắt đầu bằng cách tạo cấu hình backup đầu tiên.</p>
                            <div class="mt-6">
                                <Button
                                    @click="showCreateModal = true"
                                    label="Tạo Backup Đầu Tiên"
                                    class="p-button-primary"
                                    :disabled="!appBackupEnabled"
                                />
                            </div>
                        </div>

                        <div v-else class="space-y-4 sm:space-y-6">
                            <div v-for="config in configurations" :key="config.id" class="border-b border-surface-border pb-4 sm:pb-6 last:border-b-0">
                                <div class="flex flex-col lg:flex-row lg:items-start justify-between gap-4">
                                    <div class="flex-1 min-w-0">
                                        <div class="flex flex-col sm:flex-row sm:items-center gap-2 sm:gap-3 mb-2">
                                            <h3 class="text-base sm:text-lg font-medium truncate">{{ config.name }}</h3>
                                            <div class="flex flex-wrap gap-2">
                                                <Tag
                                                    :value="config.is_active ? 'Hoạt động' : 'Tạm dừng'"
                                                    :severity="config.is_active ? 'success' : 'danger'"
                                                    class="text-xs"
                                                />
                                                <Tag
                                                    v-if="googleDriveEnabled && config.google_drive_enabled && config.google_drive_config?.folder_name"
                                                    :value="`📁 ${config.google_drive_config.folder_name}`"
                                                    severity="info"
                                                    icon="pi pi-google"
                                                    class="text-xs max-w-[250px] truncate"
                                                />
                                                <Tag
                                                    v-else-if="googleDriveEnabled && config.google_drive_enabled"
                                                    value="Google Drive (chưa chọn folder)"
                                                    severity="warn"
                                                    icon="pi pi-google"
                                                    class="text-xs"
                                                />
                                            </div>
                                        </div>
                                        <p class="text-xs sm:text-sm text-muted-color mb-2 truncate">{{ config.schedule_description }}</p>
                                        <div class="flex flex-col sm:flex-row sm:items-center gap-1 sm:gap-4 text-xs sm:text-sm text-muted-color">
                                            <span class="truncate">Lần cuối: {{ formatDate(config.last_run_at) }}</span>
                                            <span class="truncate">Tiếp theo: {{ formatDate(config.next_run_at) }}</span>
                                            <span class="truncate">Email: {{ config.notification_emails.length }} người nhận</span>
                                            <span v-if="googleDriveEnabled && config.google_drive_enabled && config.google_drive_config?.folder_name" class="text-blue-600 truncate">
                                                <i class="pi pi-google mr-1"></i>
                                                Folder: {{ config.google_drive_config.folder_name }}
                                            </span>
                                        </div>
                                    </div>

                                    <div class="flex flex-col sm:flex-row gap-2 flex-shrink-0">
                                        <Button
                                            @click="runBackup(config)"
                                            :disabled="!appBackupEnabled || runningBackup === config.id"
                                            :loading="runningBackup === config.id"
                                            label="Chạy ngay"
                                            icon="pi pi-play"
                                            class="p-button-success"
                                            size="small"
                                        />
                                        <Button
                                            @click="editConfig(config)"
                                            label="Sửa"
                                            icon="pi pi-pencil"
                                            severity="warn"
                                            size="small"
                                        />
                                        <Button
                                            @click="toggleConfig(config)"
                                            :label="config.is_active ? 'Tạm dừng' : 'Kích hoạt'"
                                            :icon="config.is_active ? 'pi pi-pause' : 'pi pi-play'"
                                            :disabled="!appBackupEnabled && !config.is_active"
                                            severity="contrast"
                                            size="small"
                                        />
                                        <Button
                                            @click="deleteConfig(config)"
                                            label="Xóa"
                                            icon="pi pi-trash"
                                            severity="danger"
                                            size="small"
                                        />
                                    </div>
                                </div>

                                <!-- Recent Logs -->
                                <div v-if="config.logs && config.logs.length > 0" class="mt-4">
                                    <h4 class="text-xs sm:text-sm font-medium mb-2">Lịch sử gần đây</h4>
                                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
                                        <div
                                            v-for="log in config.logs.slice(0, 3)"
                                            :key="log.id"
                                            class="flex items-center gap-2 p-2 surface-ground border border-surface-border rounded text-xs sm:text-sm min-w-0"
                                        >
                                            <div
                                                :class="{
                                                    'w-2 h-2 rounded-full flex-shrink-0': true,
                                                    'bg-green-500': log.status === 'success',
                                                    'bg-red-500': log.status === 'failed',
                                                    'bg-blue-500': log.status === 'running'
                                                }"
                                            ></div>
                                            <span class="text-muted-color truncate flex-1">{{ formatDate(log.started_at) }}</span>
                                            <span v-if="log.formatted_file_size" class="text-muted-color text-xs flex-shrink-0">{{ log.formatted_file_size }}</span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </template>
                </Card>
            </div>

            <!-- Create/Edit Backup Modal -->
            <BackupConfigModal
                :show="showCreateModal || showEditModal"
                :config="editingConfig"
                :google-drive-enabled="googleDriveEnabled"
                @close="closeModal"
                @saved="handleConfigSaved"
            />

        <!-- Google Drive Folder Picker Modal -->
        <GoogleDriveFolderPicker
            :show="showFolderPicker"
            @close="showFolderPicker = false"
            @selected="handleFolderSelected"
        />
    </div>

    <!-- Toast Messages -->
    <Toast />
</template>

<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import { useToast } from 'primevue/usetoast'
import Button from 'primevue/button'
import Card from 'primevue/card'
import Tag from 'primevue/tag'
import Toast from 'primevue/toast'
import BackupConfigModal from '@/Components/BackupConfigModal.vue'
import GoogleDriveFolderPicker from '@/Components/GoogleDriveFolderPicker.vue'

// Toast setup
const toast = useToast()

// Props
const props = defineProps({
    configurations: {
        type: Array,
        default: () => []
    },
    // Backup tự động trong ứng dụng đã được thay bằng script + NAS (config/backup.php)
    appBackupEnabled: {
        type: Boolean,
        default: false
    },
    googleDriveEnabled: {
        type: Boolean,
        default: false
    }
})

// Thông báo THẬT từ server (thành công hay lỗi). Trước đây mỗi thao tác tự hiện toast "thành công" viết cứng
// bất kể kết quả, còn flash của server không được hiển thị ở đâu cả.
const page = usePage()
const flash = computed(() => page.props.flash)
watch(
    flash,
    (val) => {
        if (val?.message) {
            toast.add({
                severity: val.type === 'error' ? 'error' : 'success',
                summary: val.type === 'error' ? 'Lỗi' : 'Thành công',
                detail: val.message,
                life: 6000
            })
        }
    },
    { immediate: true }
)

// Reactive data
const showCreateModal = ref(false)
const showEditModal = ref(false)
const showFolderPicker = ref(false)
const editingConfig = ref(null)
const runningBackup = ref(null)

// Computed properties
const activeConfigs = computed(() =>
    props.configurations.filter(config => config.is_active).length
)

const totalBackups = computed(() =>
    props.configurations.reduce((total, config) => total + (config.logs?.length || 0), 0)
)

// Chỉ tính bản thành công: trước đây lấy cả bản thất bại nên "backup cuối" có thể là một lần lỗi.
// Lưu ý: chỉ xét vài log gần nhất của mỗi cấu hình (server giới hạn), nên có thể là "Chưa có" dù từng có bản thành công cũ hơn.
const lastBackupTime = computed(() => {
    const successLogs = props.configurations
        .flatMap(config => config.logs || [])
        .filter(log => log.status === 'success')
    if (successLogs.length === 0) return 'Chưa có'

    const latestLog = [...successLogs].sort((a, b) => new Date(b.started_at) - new Date(a.started_at))[0]
    return formatDate(latestLog.started_at)
})

const googleDriveConnected = computed(() => {
    return props.configurations.some(config =>
        config.google_drive_enabled &&
        config.google_drive_config?.folder_name
    )
})

const googleDriveConfigsCount = computed(() => {
    return props.configurations.filter(config =>
        config.google_drive_enabled &&
        config.google_drive_config?.folder_name
    ).length
})

// Methods
const formatDate = (dateString) => {
    if (!dateString) return 'Chưa có'
    try {
        const date = new Date(dateString)
        if (isNaN(date.getTime())) return 'Không hợp lệ'

        return date.toLocaleDateString('vi-VN', {
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit'
        })
    } catch {
        return 'Không hợp lệ'
    }
}

const closeModal = () => {
    showCreateModal.value = false
    showEditModal.value = false
    editingConfig.value = null
}

const editConfig = (config) => {
    editingConfig.value = config
    showEditModal.value = true
}

const handleConfigSaved = () => {
    // Lưu bằng Inertia nên props đã được làm mới; không reload trang để thông báo của server còn kịp hiện
    closeModal()
}

const runBackup = (config) => {
    runningBackup.value = config.id

    // Kết quả và thông báo (thành công hay lỗi) do server quyết định, hiện qua flash ở trên
    router.post(`/backup/configurations/${config.id}/run`, {}, {
        preserveScroll: true,
        onFinish: () => {
            runningBackup.value = null
        }
    })
}

const toggleConfig = (config) => {
    // Không tự đổi trạng thái ở phía trình duyệt: server có thể từ chối (backup trong ứng dụng đang tạm dừng)
    router.patch(`/backup/configurations/${config.id}`, { is_active: !config.is_active }, {
        preserveScroll: true
    })
}

const deleteConfig = (config) => {
    const confirmed = confirm(`Bạn có chắc chắn muốn xóa cấu hình backup "${config.name}"?\n\nThao tác này sẽ xóa vĩnh viễn cấu hình và tất cả lịch sử backup liên quan.`)

    if (!confirmed) return

    router.delete(`/backup/configurations/${config.id}`, {
        preserveScroll: true
    })
}

const handleFolderSelected = (folder) => {
    showFolderPicker.value = false
    // Handle folder selection
    console.log('Selected folder:', folder)
}

// Mounted
onMounted(() => {
    // Google Drive connection status is now computed from configurations
})
</script>
