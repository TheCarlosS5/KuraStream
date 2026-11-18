package com.kurastream.app.core.update

import android.content.ActivityNotFoundException
import android.widget.Toast
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.material3.*
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier

/** Offer, progress and hand-off to the system installer for a newer app build served by the user's server. */
@Composable
fun UpdateDialog(
    state: UpdateUiState,
    onUpdate: () -> Unit,
    onDismiss: () -> Unit,
    installIntent: (java.io.File) -> android.content.Intent
) {
    val context = androidx.compose.ui.platform.LocalContext.current
    when (state) {
        UpdateUiState.None -> Unit
        is UpdateUiState.Available -> AlertDialog(
            onDismissRequest = onDismiss,
            title = { Text("Actualización disponible") },
            text = {
                Text(
                    "Hay una nueva versión de KuraStream (${state.update.versionName}) disponible." +
                        (state.update.notes?.let { "\n\n$it" } ?: "")
                )
            },
            confirmButton = { TextButton(onClick = onUpdate) { Text("Actualizar") } },
            dismissButton = { TextButton(onClick = onDismiss) { Text("Más tarde") } }
        )
        is UpdateUiState.Downloading -> AlertDialog(
            onDismissRequest = {},
            title = { Text("Descargando ${state.update.versionName}") },
            text = { LinearProgressIndicator(progress = { state.percent / 100f }, modifier = Modifier.fillMaxWidth()) },
            confirmButton = { TextButton(onClick = onDismiss) { Text("Cancelar") } }
        )
        is UpdateUiState.Failed -> AlertDialog(
            onDismissRequest = onDismiss,
            title = { Text("No se pudo actualizar") },
            text = { Text(state.message) },
            confirmButton = { TextButton(onClick = onUpdate) { Text("Reintentar") } },
            dismissButton = { TextButton(onClick = onDismiss) { Text("Cerrar") } }
        )
        is UpdateUiState.ReadyToInstall -> AlertDialog(
            onDismissRequest = onDismiss,
            title = { Text("Lista para instalar") },
            text = {
                Text("Descargada y verificada. Android te pedirá confirmar la instalación; si es la primera vez, permite instalar apps desde KuraStream.")
            },
            confirmButton = {
                TextButton(onClick = {
                    try {
                        if (!context.packageManager.canRequestPackageInstalls()) {
                            context.startActivity(
                                android.content.Intent(
                                    android.provider.Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,
                                    android.net.Uri.parse("package:${context.packageName}")
                                ).addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK)
                            )
                        } else {
                            // Keep the file available if the user cancels the system installer.
                            context.startActivity(installIntent(state.file))
                        }
                    } catch (_: ActivityNotFoundException) {
                        Toast.makeText(context, "No se pudo abrir el instalador de Android.", Toast.LENGTH_LONG).show()
                    } catch (_: SecurityException) {
                        Toast.makeText(context, "Android bloqueó la instalación de la actualización.", Toast.LENGTH_LONG).show()
                    }
                }) { Text("Instalar") }
            },
            dismissButton = { TextButton(onClick = onDismiss) { Text("Cancelar") } }
        )
    }
}
