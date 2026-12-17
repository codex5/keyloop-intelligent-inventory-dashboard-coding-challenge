import SwiftUI

struct LoginView: View {
    @Environment(SessionStore.self) private var session
    @State private var email = ""
    @State private var password = ""
    @State private var error: String?
    @State private var busy = false
    @State private var showServer = false
    @FocusState private var focus: Field?

    private enum Field { case email, password }

    /// Seeded demo users (backend/database/seeders); local demo data only.
    private static let demoPassword = "demo-password-123"
    private static let demoUsers: [(label: String, email: String)] = [
        ("Northside manager", "manager@northside.example"),
        ("Riverside manager", "manager@riverside.example"),
        ("Group admin", "admin@group.example"),
    ]

    var body: some View {
        @Bindable var session = session
        NavigationStack {
            Form {
                Section {
                    VStack(spacing: 8) {
                        Image(systemName: "car.side.fill")
                            .font(.system(size: 44))
                            .foregroundStyle(.tint)
                        Text("Smart Inventory").font(.title.bold())
                        Text("Dealership stock and aging vehicles")
                            .font(.subheadline).foregroundStyle(.secondary)
                    }
                    .frame(maxWidth: .infinity)
                    .padding(.vertical, 8)
                    .listRowBackground(Color.clear)
                }

                if let message = error ?? session.notice {
                    Section {
                        Label(message, systemImage: "exclamationmark.triangle.fill")
                            .foregroundStyle(.red)
                            .accessibilityIdentifier("loginError")
                    }
                }

                Section("Sign in") {
                    TextField("Email", text: $email)
                        .textContentType(.username)
                        .keyboardType(.emailAddress)
                        .textInputAutocapitalization(.never)
                        .autocorrectionDisabled()
                        .focused($focus, equals: .email)
                        .submitLabel(.next)
                        .onSubmit { focus = .password }
                        .accessibilityIdentifier("email")
                    SecureField("Password", text: $password)
                        .textContentType(.password)
                        .focused($focus, equals: .password)
                        .submitLabel(.go)
                        .onSubmit { Task { await signIn() } }
                        .accessibilityIdentifier("password")
                    Button {
                        Task { await signIn() }
                    } label: {
                        HStack {
                            Spacer()
                            if busy { ProgressView() } else { Text("Sign in").bold() }
                            Spacer()
                        }
                    }
                    .disabled(busy || email.isEmpty || password.isEmpty)
                    .accessibilityIdentifier("signIn")
                }

                Section {
                    ForEach(Self.demoUsers, id: \.email) { demo in
                        Button {
                            email = demo.email
                            password = Self.demoPassword
                            Task { await signIn() }
                        } label: {
                            LabeledContent(demo.label, value: demo.email)
                        }
                        .disabled(busy)
                    }
                } header: {
                    Text("Demo users")
                } footer: {
                    Text("Local demo data only. Password: \(Self.demoPassword)")
                }

                Section {
                    DisclosureGroup("Server", isExpanded: $showServer) {
                        TextField("API address", text: $session.serverURL)
                            .keyboardType(.URL)
                            .textInputAutocapitalization(.never)
                            .autocorrectionDisabled()
                            .accessibilityIdentifier("serverURL")
                        Button("Reset to \(SessionStore.defaultServer)") {
                            session.serverURL = SessionStore.defaultServer
                        }
                        .font(.footnote)
                    }
                } footer: {
                    Text("The Docker load balancer listens on port 8088. On a real device use your Mac's address, for example http://192.168.1.20:8088.")
                }
            }
            .navigationBarTitleDisplayMode(.inline)
        }
    }

    private func signIn() async {
        guard !busy, !email.isEmpty, !password.isEmpty else { return }
        busy = true
        error = nil
        defer { busy = false }
        do {
            try await session.signIn(email: email, password: password)
            password = ""
        } catch {
            self.error = error.localizedDescription
        }
    }
}
