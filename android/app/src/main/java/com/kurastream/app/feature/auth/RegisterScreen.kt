package com.kurastream.app.feature.auth

import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Visibility
import androidx.compose.material.icons.filled.VisibilityOff
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusDirection
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.input.VisualTransformation
import androidx.compose.ui.unit.dp
import com.kurastream.app.R
import com.kurastream.app.core.designsystem.component.KuraButton
import com.kurastream.app.core.designsystem.theme.KuraColors
import com.kurastream.app.core.designsystem.theme.KuraDimens
import com.kurastream.app.core.designsystem.theme.KuraShapes
import com.kurastream.app.core.model.User

@Composable
fun RegisterScreen(
    viewModel: AuthViewModel,
    onRegisterSuccess: (User) -> Unit,
    onNavigateToLogin: () -> Unit
) {
    val state by viewModel.uiState.collectAsState()
    val focusManager = LocalFocusManager.current
    var passwordVisible by remember { mutableStateOf(false) }

    AuthScaffold(
        posters = state.showcasePosters,
        isLogin = false,
        onSelectLogin = onNavigateToLogin,
        onSelectRegister = {}
    ) {
        OutlinedTextField(
            value = state.usernameInput,
            onValueChange = viewModel::onUsernameChanged,
            modifier = Modifier.fillMaxWidth(),
            label = { Text(stringResource(R.string.username)) },
            supportingText = {
                Text("De 3 a 32 caracteres: letras, números, punto, guion o guion bajo", color = KuraColors.TextMuted)
            },
            singleLine = true,
            keyboardOptions = KeyboardOptions(
                keyboardType = KeyboardType.Text,
                imeAction = ImeAction.Next
            ),
            keyboardActions = KeyboardActions(
                onNext = { focusManager.moveFocus(FocusDirection.Down) }
            ),
            shape = KuraShapes.Control,
            colors = authFieldColors()
        )

        Spacer(modifier = Modifier.height(KuraDimens.Space3))

        OutlinedTextField(
            value = state.passwordInput,
            onValueChange = viewModel::onPasswordChanged,
            modifier = Modifier.fillMaxWidth(),
            label = { Text(stringResource(R.string.password)) },
            supportingText = { Text("Mínimo 8 caracteres", color = KuraColors.TextMuted) },
            singleLine = true,
            visualTransformation = if (passwordVisible) VisualTransformation.None else PasswordVisualTransformation(),
            keyboardOptions = KeyboardOptions(
                keyboardType = KeyboardType.Password,
                imeAction = ImeAction.Done
            ),
            keyboardActions = KeyboardActions(
                onDone = {
                    focusManager.clearFocus()
                    viewModel.register(onRegisterSuccess)
                }
            ),
            trailingIcon = {
                val icon = if (passwordVisible) Icons.Default.VisibilityOff else Icons.Default.Visibility
                val description = if (passwordVisible) "Ocultar contraseña" else "Mostrar contraseña"
                IconButton(onClick = { passwordVisible = !passwordVisible }) {
                    Icon(imageVector = icon, contentDescription = description, tint = KuraColors.TextSecondary)
                }
            },
            shape = KuraShapes.Control,
            colors = authFieldColors()
        )

        val error = state.errorMessage
        if (error != null) {
            Spacer(modifier = Modifier.height(KuraDimens.Space3))
            Text(
                text = error,
                style = MaterialTheme.typography.bodyMedium,
                color = KuraColors.Danger,
                modifier = Modifier.fillMaxWidth()
            )
        }

        Spacer(modifier = Modifier.height(KuraDimens.Space6))

        KuraButton(
            onClick = {
                focusManager.clearFocus()
                viewModel.register(onRegisterSuccess)
            },
            modifier = Modifier
                .fillMaxWidth()
                .height(52.dp),
            enabled = !state.isLoading && state.usernameInput.isNotBlank() && state.passwordInput.isNotBlank(),
            text = if (state.isLoading) "Creando cuenta…" else stringResource(R.string.register)
        )
    }
}
