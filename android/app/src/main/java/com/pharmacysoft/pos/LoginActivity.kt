package com.pharmacysoft.pos

import android.content.Intent
import android.os.Bundle
import android.view.View
import android.view.inputmethod.EditorInfo
import android.widget.Button
import android.widget.EditText
import android.widget.TextView
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.launch

/**
 * Sign in (server, email, password), then pick the branch to work in — skipped when the
 * user has one branch or an admin locked this phone to one. The phone registers itself
 * with the server on sign-in (Devices page on the web).
 */
class LoginActivity : ScreenActivity() {
    override val tabletColumnDp = 480
    private lateinit var session: Session

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        session = Session(this)
        SunmiPrinter.bind(this)

        if (session.isSignedIn && session.branchId != 0) {
            openHome()
            return
        }

        setContentView(R.layout.activity_login)
        val server = findViewById<EditText>(R.id.server)
        val email = findViewById<EditText>(R.id.email)
        val password = findViewById<EditText>(R.id.password)
        val signIn = findViewById<Button>(R.id.signIn)
        val error = findViewById<TextView>(R.id.error)

        val serverRow = findViewById<View>(R.id.serverRow)
        val serverBox = findViewById<View>(R.id.serverBox)
        fun showServerField() {
            serverRow.visibility = View.GONE
            serverBox.visibility = View.VISIBLE
        }
        findViewById<TextView>(R.id.serverText).text = "Server: ${session.server.removePrefix("https://").removePrefix("http://")}"
        findViewById<View>(R.id.changeServer).setOnClickListener { showServerField(); server.requestFocus() }
        if (session.server.isEmpty()) showServerField()
        val version = Updater.installedVersion(this)
        findViewById<TextView>(R.id.version).text = "Version $version"

        server.setText(session.server)
        email.setText(session.email)
        if (session.email.isNotEmpty()) password.requestFocus()

        // Signed in already but the branch wasn't chosen (app closed on the picker).
        if (session.isSignedIn) pickBranch()

        fun submit() {
            val url = Session.normalizeServer(server.text.toString())
            val mail = email.text.toString().trim()
            val pass = password.text.toString()
            error.visibility = View.GONE
            when {
                mail.isEmpty() || pass.isEmpty() -> return showError(error, "Enter your email and password.")
                url.isEmpty() -> { showServerField(); return showError(error, "Enter the server address (the web app's address).") }
            }
            session.server = url
            session.email = mail
            server.setText(url)
            signIn.isEnabled = false
            signIn.text = "Signing in…"
            lifecycleScope.launch {
                try {
                    session.branchId = 0
                    Api(session, version).login(mail, pass)
                    if (!session.can("sales:create") && !session.can("products:view")) {
                        session.signOut()
                        showError(error, "${session.userName.ifEmpty { "This account" }} can't sell or check stock. Ask an admin.")
                        return@launch
                    }
                    password.setText("")
                    pickBranch()
                } catch (e: ApiException) {
                    showError(error, e.message ?: "Sign-in failed")
                } finally {
                    signIn.isEnabled = true
                    signIn.text = "Sign in"
                }
            }
        }

        signIn.setOnClickListener { submit() }
        password.setOnEditorActionListener { _, actionId, _ ->
            if (actionId == EditorInfo.IME_ACTION_DONE) { submit(); true } else false
        }
    }

    private fun pickBranch() {
        val branches = session.branches
        val locked = branches.firstOrNull { it.id == session.lockedBranchId }
        when {
            locked != null -> { session.branchId = locked.id; openHome() }
            branches.isEmpty() -> {
                session.signOut()
                showError(findViewById(R.id.error), "You aren't assigned to any branch. Ask an admin.")
            }
            branches.size == 1 -> { session.branchId = branches[0].id; openHome() }
            else -> {
                hideKeyboard()
                val sheet = Sheet(this).title("Which branch?", "Sales, stock and receipts are for this branch.").cancelable(false)
                branches.forEach { b ->
                    sheet.body.addView(menuRow(R.drawable.ic_package, b.name, b.code) { sheet.dismiss(); session.branchId = b.id; openHome() })
                }
                sheet.button("Sign out", ButtonKind.SECONDARY) { session.signOut() }
                sheet.show()
            }
        }
    }

    private fun showError(view: TextView, message: String) {
        hideKeyboard()
        view.text = message
        view.visibility = View.VISIBLE
    }

    private fun openHome() {
        AppState.tillLoaded = false
        startActivity(Intent(this, if (session.can("sales:create")) PosActivity::class.java else StockActivity::class.java))
        finish()
    }
}
