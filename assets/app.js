(function () {
    "use strict";

    let csrfToken = document.body.getAttribute("data-csrf") || "";
    let currentRestoreTarget = null;

    const $ = (id) => document.getElementById(id);

    function showToast(message, type) {
        const el = $("toast");
        el.textContent = message;
        el.className = type === "error" ? "toast-error" : (type === "success" ? "toast-success" : "");
        el.classList.remove("hidden");
        clearTimeout(el._timer);
        el._timer = setTimeout(() => el.classList.add("hidden"), 4500);
    }

    async function apiCall(action, method, body) {
        const opts = {
            method: method || "GET",
            headers: {
                "Accept": "application/json",
                "X-CSRF-Token": csrfToken
            }
        };
        if (body !== undefined) {
            opts.headers["Content-Type"] = "application/json";
            opts.body = JSON.stringify(body);
        }
        const res = await fetch("api.php?action=" + encodeURIComponent(action), opts);
        const data = await res.json().catch(() => ({ ok: false, error: "Respons server tidak valid." }));
        if (!res.ok && !data.error) {
            data.error = "Permintaan gagal (HTTP " + res.status + ").";
        }
        return data;
    }

    async function init() {
        const status = await apiCall("status", "GET");
        if (status.csrf_token) {
            csrfToken = status.csrf_token;
        }

        const params = new URLSearchParams(window.location.search);
        if (params.get("oauth") === "success") {
            showToast("Google Drive berhasil terhubung!", "success");
            window.history.replaceState({}, "", "index.php");
        } else if (params.get("oauth")) {
            showToast("Koneksi Google Drive dibatalkan atau gagal.", "error");
            window.history.replaceState({}, "", "index.php");
        }

        if (!status.installed) {
            $("viewSetup").classList.remove("hidden");
            $("viewLogin").classList.add("hidden");
            $("viewApp").classList.add("hidden");
            $("topActions").classList.add("hidden");
            return;
        }

        if (!status.authenticated) {
            $("viewSetup").classList.add("hidden");
            $("viewLogin").classList.remove("hidden");
            $("viewApp").classList.add("hidden");
            $("topActions").classList.add("hidden");
            return;
        }

        $("viewSetup").classList.add("hidden");
        $("viewLogin").classList.add("hidden");
        $("viewApp").classList.remove("hidden");
        $("topActions").classList.remove("hidden");
        await loadDashboardData();
    }

    async function loadDashboardData() {
        const res = await apiCall("get_config", "GET");
        if (!res.ok) {
            showToast(res.error || "Gagal memuat pengaturan.", "error");
            return;
        }
        const c = res.config;
        $("siteBadge").textContent = c.site_name || "Website";

        // Overview stats
        const lastStatus = c.schedule && c.schedule.last_status;
        $("statLastStatus").textContent = lastStatus === "success" ? "Berhasil" : (lastStatus === "failed" ? "Perlu Perhatian" : "Belum Ada");
        $("statLastTime").textContent = (c.schedule && c.schedule.last_run_at) ? "Terakhir: " + c.schedule.last_run_at : "Belum pernah dicadangkan";

        const activeClouds = [];
        if (c.destinations.gdrive.enabled) activeClouds.push("Google Drive");
        if (c.destinations.r2.enabled) activeClouds.push("Cloudflare R2");
        if (c.destinations.mega.enabled) activeClouds.push("MEGA");
        $("statClouds").textContent = activeClouds.length + " Cloud";
        $("statCloudNames").textContent = activeClouds.length ? activeClouds.join(", ") : "Belum ada cloud aktif";

        const freqLabels = { daily: "Setiap Hari", "12hours": "Setiap 12 Jam", "6hours": "Setiap 6 Jam", weekly: "Setiap Minggu", monthly: "Setiap Bulan" };
        $("statSchedule").textContent = c.schedule.enabled ? (freqLabels[c.schedule.frequency] || "Harian") : "Dijeda";
        $("statRetention").textContent = "Simpan " + (c.schedule.retention_count || 7) + " cadangan terakhir";

        // Populate Cloud form
        $("gdEnabled").checked = !!c.destinations.gdrive.enabled;
        $("gdClientId").value = c.destinations.gdrive.client_id || "";
        $("gdFolder").value = c.destinations.gdrive.folder_name || "SafeVault Backups";
        $("oauthRedirectText").textContent = res.oauth_redirect || "";
        $("gdStatusBadge").textContent = c.destinations.gdrive.connected ? "Terhubung" : "Belum Terhubung";
        $("gdStatusBadge").className = "badge " + (c.destinations.gdrive.connected ? "badge-green" : "badge-gray");

        $("r2Enabled").checked = !!c.destinations.r2.enabled;
        $("r2AccountId").value = c.destinations.r2.account_id || "";
        $("r2Bucket").value = c.destinations.r2.bucket || "";
        $("r2AccessKey").value = c.destinations.r2.access_key_id || "";
        $("r2Prefix").value = c.destinations.r2.prefix || "safevault/";

        $("megaEnabled").checked = !!c.destinations.mega.enabled;
        $("megaMode").value = c.destinations.mega.mode || "s4";
        $("megaEndpoint").value = c.destinations.mega.endpoint || "https://s3.eu-central-1.s4.mega.io";
        $("megaRegion").value = c.destinations.mega.region || "eu-central-1";
        $("megaAccessKey").value = c.destinations.mega.access_key_id || "";
        $("megaBucket").value = c.destinations.mega.bucket || "";
        $("megaPrefix").value = c.destinations.mega.prefix || "safevault/";
        $("megaRcloneRemote").value = c.destinations.mega.rclone_remote || "mega:SafeVaultBackups";
        toggleMegaFields();

        // Populate Website & DB form
        $("siteNameInput").value = c.site_name || "";
        $("targetPreset").value = c.target.preset || "wordpress";
        $("targetRoot").value = c.target.root_path || "";
        $("includeFiles").checked = !!c.target.include_files;
        $("includeDb").checked = !!c.target.include_database;
        $("excludePatterns").value = (c.target.exclude_patterns || []).join("\n");

        $("dbDriver").value = c.database.driver || "mysql";
        $("dbHost").value = c.database.host || "127.0.0.1";
        $("dbPort").value = c.database.port || 3306;
        $("dbName").value = c.database.name || "";
        $("dbUser").value = c.database.user || "";

        $("encEnabled").checked = !!c.encryption.enabled;

        // Populate Schedule & Notif
        $("schedEnabled").checked = !!c.schedule.enabled;
        $("schedFreq").value = c.schedule.frequency || "daily";
        $("schedRetention").value = c.schedule.retention_count || 7;
        $("cronUrlText").textContent = res.cron_url || "";
        $("cliCronText").textContent = res.cli_cron || "";

        $("notifEmailEnabled").checked = !!c.notifications.email_enabled;
        $("notifEmailTo").value = c.notifications.email_to || "";
        $("notifTgEnabled").checked = !!c.notifications.telegram_enabled;
        $("notifTgChatId").value = c.notifications.telegram_chat_id || "";
        $("notifWebhookEnabled").checked = !!c.notifications.webhook_enabled;
        $("notifWebhookUrl").value = c.notifications.webhook_url || "";

        await loadLogs();
    }

    function toggleMegaFields() {
        const isRclone = $("megaMode").value === "rclone";
        $("megaS4Fields").classList.toggle("hidden", isRclone);
        $("megaRcloneFields").classList.toggle("hidden", !isRclone);
    }

    async function loadLogs() {
        const res = await apiCall("logs", "GET");
        const box = $("logList");
        if (!res.ok || !res.logs || res.logs.length === 0) {
            box.innerHTML = "<p class='hint'>Belum ada catatan aktivitas.</p>";
            return;
        }
        box.innerHTML = res.logs.slice(0, 15).map((item) => {
            const cls = item.level === "SUCCESS" ? "badge-green" : (item.level === "ERROR" ? "badge-red" : (item.level === "WARNING" ? "badge-amber" : "badge-gray"));
            return "<div class='log-item'>"
                + "<span class='log-time'>" + escapeHtml(item.time) + "</span>"
                + "<span class='badge " + cls + "'>" + escapeHtml(item.level) + "</span>"
                + "<span>" + escapeHtml(item.message) + "</span>"
                + "</div>";
        }).join("");
    }

    async function loadBackups() {
        const tbody = $("backupTableBody");
        const errBox = $("backupListErrors");
        errBox.classList.add("hidden");
        tbody.innerHTML = "<tr><td colspan='6' class='hint'>Sedang mengambil daftar cadangan dari cloud...</td></tr>";

        const res = await apiCall("list_backups", "GET");
        if (!res.ok) {
            tbody.innerHTML = "<tr><td colspan='6' class='hint'>" + escapeHtml(res.error || "Gagal memuat daftar.") + "</td></tr>";
            return;
        }

        if (res.errors && Object.keys(res.errors).length > 0) {
            const msgs = Object.entries(res.errors).map(([k, v]) => k.toUpperCase() + ": " + v).join(" | ");
            errBox.textContent = "Sebagian cloud tidak dapat dibaca: " + msgs;
            errBox.classList.remove("hidden");
        }

        if (!res.backups || res.backups.length === 0) {
            tbody.innerHTML = "<tr><td colspan='6' class='hint'>Belum ada arsip backup ditemukan di cloud yang aktif.</td></tr>";
            return;
        }

        tbody.innerHTML = res.backups.map((b) => {
            const encBadge = b.encrypted ? "<span class='badge badge-amber'>Terenkripsi AES</span>" : "<span class='badge badge-gray'>ZIP Standar</span>";
            return "<tr>"
                + "<td><strong>" + escapeHtml(b.name) + "</strong></td>"
                + "<td><span class='badge badge-blue'>" + escapeHtml(b.provider_name) + "</span></td>"
                + "<td>" + escapeHtml(b.size_human) + "</td>"
                + "<td>" + escapeHtml(b.created_at || "") + "</td>"
                + "<td>" + encBadge + "</td>"
                + "<td>"
                + "<div class='btn-group'>"
                + "<button type='button' class='btn btn-primary btn-sm btn-open-restore' data-provider='" + escapeHtml(b.provider) + "' data-id='" + escapeHtml(b.id) + "' data-name='" + escapeHtml(b.name) + "' data-enc='" + (b.encrypted ? "1" : "0") + "'>Pulihkan</button>"
                + "<button type='button' class='btn btn-outline btn-sm btn-del-backup' data-provider='" + escapeHtml(b.provider) + "' data-id='" + escapeHtml(b.id) + "'>Hapus</button>"
                + "</div>"
                + "</td>"
                + "</tr>";
        }).join("");
    }

    function collectConfigPayload() {
        return {
            site_name: $("siteNameInput").value.trim(),
            target: {
                preset: $("targetPreset").value,
                root_path: $("targetRoot").value.trim(),
                include_files: $("includeFiles").checked,
                include_database: $("includeDb").checked,
                exclude_patterns: $("excludePatterns").value.split("\n").map((s) => s.trim()).filter(Boolean)
            },
            database: {
                driver: $("dbDriver").value,
                host: $("dbHost").value.trim(),
                port: parseInt($("dbPort").value, 10) || 3306,
                name: $("dbName").value.trim(),
                user: $("dbUser").value.trim(),
                password: $("dbPass").value
            },
            encryption: {
                enabled: $("encEnabled").checked,
                passphrase: $("encPass").value
            },
            schedule: {
                enabled: $("schedEnabled").checked,
                frequency: $("schedFreq").value,
                retention_count: parseInt($("schedRetention").value, 10) || 7
            },
            destinations: {
                gdrive: {
                    enabled: $("gdEnabled").checked,
                    client_id: $("gdClientId").value.trim(),
                    client_secret: $("gdClientSecret").value,
                    folder_name: $("gdFolder").value.trim()
                },
                r2: {
                    enabled: $("r2Enabled").checked,
                    account_id: $("r2AccountId").value.trim(),
                    bucket: $("r2Bucket").value.trim(),
                    access_key_id: $("r2AccessKey").value.trim(),
                    secret_access_key: $("r2SecretKey").value,
                    prefix: $("r2Prefix").value.trim()
                },
                mega: {
                    enabled: $("megaEnabled").checked,
                    mode: $("megaMode").value,
                    endpoint: $("megaEndpoint").value.trim(),
                    region: $("megaRegion").value.trim(),
                    access_key_id: $("megaAccessKey").value.trim(),
                    secret_access_key: $("megaSecretKey").value,
                    bucket: $("megaBucket").value.trim(),
                    prefix: $("megaPrefix").value.trim(),
                    rclone_remote: $("megaRcloneRemote").value.trim()
                }
            },
            notifications: {
                email_enabled: $("notifEmailEnabled").checked,
                email_to: $("notifEmailTo").value.trim(),
                telegram_enabled: $("notifTgEnabled").checked,
                telegram_bot_token: $("notifTgToken").value,
                telegram_chat_id: $("notifTgChatId").value.trim(),
                webhook_enabled: $("notifWebhookEnabled").checked,
                webhook_url: $("notifWebhookUrl").value.trim()
            }
        };
    }

    async function saveAllConfig() {
        const res = await apiCall("save_config", "POST", collectConfigPayload());
        if (res.ok) {
            showToast("Pengaturan berhasil disimpan.", "success");
            await loadDashboardData();
        } else {
            showToast(res.error || "Gagal menyimpan pengaturan.", "error");
        }
    }

    function escapeHtml(str) {
        return String(str || "").replace(/[&<>"']/g, (ch) => ({
            "&": "&amp;", "<": "&lt;", ">": "&gt;", "\"": "&quot;", "'": "&#39;"
        }[ch]));
    }

    // Event bindings
    $("formSetup").addEventListener("submit", async (e) => {
        e.preventDefault();
        const res = await apiCall("setup_admin", "POST", {
            site_name: $("setupSiteName").value.trim(),
            username: $("setupUser").value.trim(),
            password: $("setupPass").value
        });
        if (res.ok) {
            showToast("Akun admin siap digunakan.", "success");
            await init();
        } else {
            showToast(res.error || "Gagal membuat akun.", "error");
        }
    });

    $("formLogin").addEventListener("submit", async (e) => {
        e.preventDefault();
        const res = await apiCall("login", "POST", {
            username: $("loginUser").value.trim(),
            password: $("loginPass").value
        });
        if (res.ok) {
            showToast("Berhasil masuk.", "success");
            await init();
        } else {
            showToast(res.error || "Login gagal.", "error");
        }
    });

    $("btnLogout").addEventListener("click", async () => {
        await apiCall("logout", "POST", {});
        window.location.reload();
    });

    document.querySelectorAll(".tab-btn").forEach((btn) => {
        btn.addEventListener("click", () => {
            document.querySelectorAll(".tab-btn").forEach((b) => b.classList.remove("active"));
            document.querySelectorAll(".tab-panel").forEach((p) => p.classList.add("hidden"));
            btn.classList.add("active");
            const tab = btn.getAttribute("data-tab");
            $("tab-" + tab).classList.remove("hidden");
            if (tab === "restore") {
                loadBackups();
            }
        });
    });

    $("megaMode").addEventListener("change", toggleMegaFields);

    document.querySelectorAll(".btn-save-all").forEach((btn) => {
        btn.addEventListener("click", saveAllConfig);
    });

    $("btnAutoDetect").addEventListener("click", async () => {
        const res = await apiCall("auto_detect_db", "POST", { root_path: $("targetRoot").value.trim() });
        if (res.ok && res.result && res.result.detected) {
            const db = res.result.database;
            $("targetPreset").value = res.result.preset || "wordpress";
            $("dbDriver").value = db.driver || "mysql";
            $("dbHost").value = db.host || "127.0.0.1";
            $("dbPort").value = db.port || 3306;
            $("dbName").value = db.name || "";
            $("dbUser").value = db.user || "";
            $("dbPass").value = db.password || "";
            showToast("Database terdeteksi otomatis dari " + res.result.source + ". Klik Simpan Pengaturan.", "success");
        } else {
            showToast((res.result && res.result.message) || "Tidak dapat mendeteksi konfigurasi database secara otomatis.", "error");
        }
    });

    $("btnTestDb").addEventListener("click", async () => {
        const res = await apiCall("test_db", "POST", { database: collectConfigPayload().database });
        showToast(res.message || res.error, res.ok ? "success" : "error");
    });

    document.querySelectorAll(".btn-test-cloud").forEach((btn) => {
        btn.addEventListener("click", async () => {
            await saveAllConfig();
            const provider = btn.getAttribute("data-provider");
            showToast("Sedang menguji koneksi " + provider.toUpperCase() + "...", "");
            const res = await apiCall("test_cloud", "POST", { provider: provider });
            showToast(res.message || res.error, res.ok ? "success" : "error");
        });
    });

    $("btnConnectGDrive").addEventListener("click", async () => {
        await saveAllConfig();
        const res = await apiCall("gdrive_auth_url", "GET");
        if (res.ok && res.auth_url) {
            window.location.href = res.auth_url;
        } else {
            showToast(res.error || "Gagal membuat link otorisasi Google Drive.", "error");
        }
    });

    $("btnRunBackup").addEventListener("click", async () => {
        const btn = $("btnRunBackup");
        const box = $("backupResultBox");
        btn.disabled = true;
        btn.textContent = "Sedang Mencadangkan...";
        box.classList.add("hidden");
        try {
            const res = await apiCall("run_backup", "POST", {});
            if (res.ok) {
                box.textContent = "Backup selesai: " + res.filename + " (" + res.size_human + "), total " + res.file_count + " file dan " + res.db_tables + " tabel database.";
                box.classList.remove("hidden");
                showToast("Backup website berhasil dikirim ke cloud!", "success");
                await loadDashboardData();
            } else {
                showToast(res.error || "Backup gagal dijalankan.", "error");
            }
        } finally {
            btn.disabled = false;
            btn.textContent = "Cadangkan Sekarang";
        }
    });

    $("btnRefreshOverview").addEventListener("click", loadDashboardData);
    $("btnReloadBackups").addEventListener("click", loadBackups);

    document.querySelectorAll(".btn-copy").forEach((btn) => {
        btn.addEventListener("click", async () => {
            const text = $(btn.getAttribute("data-target")).textContent;
            await navigator.clipboard.writeText(text);
            showToast("Berhasil disalin ke clipboard.", "success");
        });
    });

    // Delegate Restore & Delete actions
    $("backupTableBody").addEventListener("click", async (e) => {
        const restoreBtn = e.target.closest(".btn-open-restore");
        if (restoreBtn) {
            currentRestoreTarget = {
                provider: restoreBtn.getAttribute("data-provider"),
                id: restoreBtn.getAttribute("data-id"),
                name: restoreBtn.getAttribute("data-name"),
                encrypted: restoreBtn.getAttribute("data-enc") === "1"
            };
            $("modalBackupName").textContent = currentRestoreTarget.name;
            $("modalEncWrap").classList.toggle("hidden", !currentRestoreTarget.encrypted);
            $("modalPassphrase").value = "";
            $("restoreModal").classList.remove("hidden");
            return;
        }

        const delBtn = e.target.closest(".btn-del-backup");
        if (delBtn) {
            if (!window.confirm("Hapus arsip backup ini dari cloud secara permanen?")) {
                return;
            }
            const res = await apiCall("delete_backup", "POST", {
                provider: delBtn.getAttribute("data-provider"),
                id: delBtn.getAttribute("data-id")
            });
            showToast(res.message || res.error, res.ok ? "success" : "error");
            if (res.ok) {
                await loadBackups();
            }
        }
    });

    $("btnCancelRestore").addEventListener("click", () => {
        $("restoreModal").classList.add("hidden");
        currentRestoreTarget = null;
    });

    $("btnConfirmRestore").addEventListener("click", async () => {
        if (!currentRestoreTarget) return;
        const btn = $("btnConfirmRestore");
        btn.disabled = true;
        btn.textContent = "Memulihkan...";
        try {
            const res = await apiCall("restore_backup", "POST", {
                provider: currentRestoreTarget.provider,
                id: currentRestoreTarget.id,
                name: currentRestoreTarget.name,
                restore_files: $("modalRestoreFiles").checked,
                restore_database: $("modalRestoreDb").checked,
                passphrase: $("modalPassphrase").value
            });
            if (res.ok) {
                showToast("Website berhasil dipulihkan (" + res.restored_files + " file, " + res.sql_queries + " query SQL).", "success");
                $("restoreModal").classList.add("hidden");
                await loadLogs();
            } else {
                showToast(res.error || "Pemulihan gagal.", "error");
            }
        } finally {
            btn.disabled = false;
            btn.textContent = "Mulai Pulihkan Sekarang";
        }
    });

    init();
})();
