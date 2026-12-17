import SwiftUI

struct AccountView: View {
    @Environment(SessionStore.self) private var session
    @State private var signingOut = false

    var body: some View {
        NavigationStack {
            Form {
                if let user = session.user {
                    Section("Signed in as") {
                        LabeledContent("Name", value: user.displayName)
                        LabeledContent("Email", value: user.email)
                        LabeledContent("Role", value: user.roleLabel)
                        if let expires = session.expiresAt {
                            LabeledContent("Session ends") {
                                Text(expires, format: .dateTime.hour().minute())
                            }
                        }
                    }
                }
                Section("Dealership") {
                    Picker("Viewing", selection: Binding(
                        get: { session.selectedDealershipId ?? 0 },
                        set: { session.selectedDealershipId = $0 }
                    )) {
                        ForEach(session.dealerships) { Text($0.name).tag($0.id) }
                    }
                    .disabled(session.dealerships.count < 2)
                }
                Section("Server") {
                    LabeledContent("API", value: session.serverURL)
                }
                Section {
                    Button(role: .destructive) {
                        signingOut = true
                        Task { await session.signOut(); signingOut = false }
                    } label: {
                        if signingOut { ProgressView() } else { Text("Sign out") }
                    }
                    .accessibilityIdentifier("signOut")
                } footer: {
                    Text("Signing out revokes this device's token on the server.")
                }
            }
            .navigationTitle("Account")
        }
    }
}
